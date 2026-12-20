<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Orchestra\Testbench\TestCase;
use RuntimeException;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\FakeAiClient;
use Shirahcan\AiClient\Laravel\Speech\MakeReadingJob;
use Shirahcan\AiClient\Laravel\Speech\ReadAloudGrace;
use Shirahcan\AiClient\Laravel\Speech\ReadAloudSettings;
use Shirahcan\AiClient\Laravel\Speech\Readings;
use Shirahcan\AiClient\Laravel\Speech\SpeechRoutes;

/**
 * An answer read aloud in the studio voice: ONE queued job per answer, streamed by polling (1.91, self-hosted-stt 04d;
 * owner 2026-12-19).
 */
class ReadAloudRoutesTest extends TestCase
{
    private FakeAiClient $ai;

    protected function getPackageProviders($app): array
    {
        return [AiClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('ai-client.trust_key', 'trust');
        $app['config']->set('ai-client.read_aloud.enabled', true);
        $app['config']->set('ai-client.read_aloud.voice', 'narrator_neutral');
        $app['config']->set('ai-client.read_aloud.task', 'portify.read_aloud');
        $app['config']->set('cache.default', 'array');
    }

    protected function defineRoutes($router): void
    {
        SpeechRoutes::mount();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $this->ai);
        $this->actingAs(new GenericUser(['id' => 42]));
        Storage::fake('local');
    }

    public function test_starting_queues_one_job_on_the_speech_queue_and_returns_the_sentences(): void
    {
        Queue::fake();

        $this->postJson('/ai/speech/reading', ['text' => "Your plan has three instalments. The first is due on the 15th!\nAsk me anything."])
            ->assertStatus(202)
            ->assertJsonPath('data.sentences', ['Your plan has three instalments.', 'The first is due on the 15th!', 'Ask me anything.']);

        Queue::assertPushedOn('speech', MakeReadingJob::class);
        Queue::assertPushed(MakeReadingJob::class, 1);
        $this->assertSame([], $this->ai->spoken, 'no voice is made inside the request');
    }

    public function test_the_job_makes_every_clip_in_order_and_the_owner_polls_and_fetches_them(): void
    {
        $id = $this->postJson('/ai/speech/reading', ['text' => 'One. Two.'])->assertStatus(202)->json('data.id');

        $this->assertSame(['One.', 'Two.'], array_column($this->ai->spoken, 'text'));
        $this->assertSame('portify.read_aloud', $this->ai->spoken[0]['task']);
        $this->getJson("/ai/speech/reading/{$id}")->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.ready', [0, 1]);
        $clip = $this->get("/ai/speech/reading/{$id}/clip/1")->assertOk();
        $this->assertSame('FAKE-MP3', $clip->getContent());
        $this->assertSame('audio/mpeg', $clip->headers->get('Content-Type'));
    }

    public function test_a_failed_sentence_is_marked_and_the_next_one_is_still_made(): void
    {
        $this->ai->queueSpeechFailure(new RuntimeException('voice box busy'));
        $id = $this->postJson('/ai/speech/reading', ['text' => 'One. Two.'])->json('data.id');

        $this->getJson("/ai/speech/reading/{$id}")->assertOk()
            ->assertJsonPath('data.failed', [0])
            ->assertJsonPath('data.ready', [1]);
        $this->get("/ai/speech/reading/{$id}/clip/0")->assertNotFound();
    }

    public function test_only_its_owner_reads_it(): void
    {
        $id = $this->postJson('/ai/speech/reading', ['text' => 'One.'])->json('data.id');

        $this->actingAs(new GenericUser(['id' => 7]));
        $this->getJson("/ai/speech/reading/{$id}")->assertNotFound();
        $this->get("/ai/speech/reading/{$id}/clip/0")->assertNotFound();
        $this->deleteJson("/ai/speech/reading/{$id}")->assertNotFound();
    }

    public function test_stop_makes_no_more_clips_and_deletes_the_made_ones(): void
    {
        Queue::fake();
        $id = $this->postJson('/ai/speech/reading', ['text' => 'One. Two. Three.'])->json('data.id');
        $readings = app(Readings::class);
        $readings->keepClip($id, 0, 'CLIP');

        $this->deleteJson("/ai/speech/reading/{$id}")->assertOk()->assertJsonPath('data.status', 'stopped');
        (new MakeReadingJob($id))->handle($this->ai, $readings, app(\Shirahcan\AiClient\Laravel\Speech\ReadAloudSettings::class));

        $this->assertSame([], $this->ai->spoken);
        $this->assertSame([], Storage::disk('local')->allFiles(Readings::DIR));
        $this->getJson("/ai/speech/reading/{$id}")->assertJsonPath('data.status', 'stopped');
    }

    public function test_off_or_without_a_voice_it_answers_404(): void
    {
        config(['ai-client.read_aloud.voice' => null]);
        $this->postJson('/ai/speech/reading', ['text' => 'One.'])->assertNotFound();
        config(['ai-client.read_aloud.voice' => 'narrator_neutral', 'ai-client.read_aloud.enabled' => false]);
        $this->postJson('/ai/speech/reading', ['text' => 'One.'])->assertNotFound();
    }

    /** 1.92 (assistant-voices 02, owner 2026-12-19): the assistant has a default a person can override. */
    public function test_the_voices_are_the_enabled_profiles_with_the_assistants_own_as_default(): void
    {
        $this->ai->speechVoices['voices'][] = ['id' => 'voice_michael', 'label' => 'Michael', 'kind' => 'profile',
            'gender' => 'male', 'accent' => 'American', 'language' => 'en', 'description' => 'Calm and steady.'];

        $data = $this->getJson('/ai/speech/voices')->assertOk()->json('data');

        $this->assertSame('narrator_neutral', $data['default']);
        $this->assertSame(['narrator_neutral', 'voice_michael'], array_column($data['voices'], 'id'), 'raw voices are never offered');
        $this->assertSame(['male', 'American'], [$data['voices'][1]['gender'], $data['voices'][1]['accent']]);
    }

    public function test_a_picked_voice_is_spoken_and_one_not_offered_is_refused(): void
    {
        $this->ai->speechVoices['voices'][] = ['id' => 'voice_michael', 'label' => 'Michael', 'kind' => 'profile'];

        $this->postJson('/ai/speech/reading', ['text' => 'One.', 'voice' => 'voice_michael'])->assertStatus(202);
        $this->assertSame('voice_michael', $this->ai->spoken[0]['voice']);

        $this->postJson('/ai/speech/reading', ['text' => 'Two.'])->assertStatus(202);
        $this->assertSame('narrator_neutral', $this->ai->spoken[1]['voice'], 'no pick = the assistant\'s own voice');

        $this->postJson('/ai/speech/reading', ['text' => 'Three.', 'voice' => 'onyx'])->assertStatus(422);
        $this->postJson('/ai/speech/reading', ['text' => 'Three.', 'voice' => 'voice_nobody'])->assertStatus(422);
        $this->assertCount(2, $this->ai->spoken);
    }

    public function test_voices_off_answers_404_and_an_unreachable_service_still_offers_the_default(): void
    {
        $this->ai->speechVoices = ['available' => false, 'reason' => null, 'voices' => []];
        $this->getJson('/ai/speech/voices')->assertOk()->assertJsonPath('data.voices.0.id', 'narrator_neutral');

        config(['ai-client.read_aloud.enabled' => false]);
        $this->getJson('/ai/speech/voices')->assertNotFound();
    }

    public function test_the_wait_for_the_first_clip_comes_from_a_product_that_sets_it_and_is_null_otherwise(): void
    {
        $this->getJson('/ai/speech/voices')->assertOk()->assertJsonPath('data.wait_seconds', null);

        $this->app->instance(ReadAloudSettings::class, new class implements ReadAloudGrace, ReadAloudSettings
        {
            public function readAloudEnabled(): bool
            {
                return true;
            }

            public function readAloudVoice(): ?string
            {
                return 'narrator_neutral';
            }

            public function readAloudTask(): string
            {
                return 'portify.read_aloud';
            }

            public function firstClipWaitSeconds(): int
            {
                return 15;
            }
        });
        $this->getJson('/ai/speech/voices')->assertOk()->assertJsonPath('data.wait_seconds', 15);
    }

    public function test_long_sentences_break_at_commas_and_never_pass_240_characters(): void
    {
        $long = str_repeat('a client may pay in parts, ', 20).'and that is all.';
        foreach (Readings::sentencesFor($long) as $s) {
            $this->assertLessThanOrEqual(Readings::MAX_SENTENCE, mb_strlen($s));
        }
        $this->assertSame([], Readings::sentencesFor(" . \n ! "));
    }
}
