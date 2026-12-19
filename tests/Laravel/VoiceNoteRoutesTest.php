<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\FakeAiClient;
use Shirahcan\AiClient\Laravel\Dictation\DictationRoutes;
use Shirahcan\AiClient\Laravel\Dictation\TranscribeAudioJob;
use Shirahcan\AiClient\Laravel\Dictation\VoiceNoteDrafts;

/**
 * Live dictation's availability and the voice note offered when it is used up (1.90, self-hosted-stt 03a).
 */
class VoiceNoteRoutesTest extends TestCase
{
    private FakeAiClient $ai;

    protected function getPackageProviders($app): array
    {
        return [AiClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.name', 'Portify');
        $app['config']->set('ai-client.trust_key', 'trust');
        $app['config']->set('ai-client.dictation.enabled', true);
        $app['config']->set('ai-client.dictation.daily_minutes', 1);
        $app['config']->set('ai-client.dictation.voice_notes.enabled', true);
        $app['config']->set('ai-client.dictation.voice_notes.max_seconds', 60);
        $app['config']->set('cache.default', 'array');
    }

    protected function defineRoutes($router): void
    {
        DictationRoutes::mount();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $this->ai);
        $this->actingAs(new GenericUser(['id' => 42]));
        Storage::fake('local');
    }

    private function wav(int $seconds): UploadedFile
    {
        $data = str_repeat("\0", 32000 * $seconds);
        $header = 'RIFF'.pack('V', 36 + strlen($data)).'WAVE'.'fmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16)
            .'data'.pack('V', strlen($data));

        return UploadedFile::fake()->createWithContent('note.wav', $header.$data)->mimeType('audio/wav');
    }

    public function test_live_is_offered_while_the_service_and_the_person_have_allowance(): void
    {
        $this->getJson('/ai/dictation/availability')->assertOk()
            ->assertJsonPath('data.live_available', true)
            ->assertJsonPath('data.voice_note_available', true)
            ->assertJsonPath('data.reason', null);
    }

    public function test_the_service_used_up_withdraws_live_and_offers_a_voice_note(): void
    {
        $this->ai->transcriptionAvailability = ['live_available' => false, 'batch_available' => true, 'retry_at' => '2026-12-20T00:00:00+00:00', 'reason' => 'daily_limit'];

        $this->getJson('/ai/dictation/availability')->assertOk()
            ->assertJsonPath('data.live_available', false)
            ->assertJsonPath('data.voice_note_available', true)
            ->assertJsonPath('data.reason', 'daily_limit')
            ->assertJsonPath('data.retry_at', '2026-12-20T00:00:00+00:00');
    }

    public function test_a_voice_note_is_kept_transcribed_on_the_batch_lane_and_its_audio_deleted(): void
    {
        $this->ai->queueTranscription('Please call me tomorrow about the job offer.');

        $id = $this->post('/ai/dictation/voice-note', ['audio' => $this->wav(4), 'surface' => 'porter'])
            ->assertStatus(202)->assertJsonPath('data.status', 'transcribing')->json('data.id');

        // The sync queue ran the job: words in, audio gone.
        $this->getJson("/ai/dictation/voice-note/{$id}")->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.text', 'Please call me tomorrow about the job offer.');
        $this->assertSame('batch', $this->ai->transcribed[0]['lane']);
        $this->assertSame('portify.voice_note.porter', $this->ai->transcribed[0]['task']);
        $this->assertSame([], Storage::disk('local')->files(VoiceNoteDrafts::DIR));
    }

    public function test_only_its_owner_can_read_a_voice_note(): void
    {
        Queue::fake();
        $id = $this->post('/ai/dictation/voice-note', ['audio' => $this->wav(2), 'surface' => 'porter'])->assertStatus(202)->json('data.id');
        Queue::assertPushed(TranscribeAudioJob::class);

        $this->actingAs(new GenericUser(['id' => 7]));
        $this->getJson("/ai/dictation/voice-note/{$id}")->assertNotFound();
    }

    public function test_a_note_past_the_limit_is_refused_and_a_failed_one_says_so(): void
    {
        $this->post('/ai/dictation/voice-note', ['audio' => $this->wav(70), 'surface' => 'porter'])->assertStatus(422);

        // An empty fake queue refuses, like a service with no cleared key: the job fails and the draft says so.
        $id = $this->post('/ai/dictation/voice-note', ['audio' => $this->wav(2), 'surface' => 'porter'])->json('data.id');
        $this->getJson("/ai/dictation/voice-note/{$id}")->assertOk()->assertJsonPath('data.status', 'failed');
    }

    public function test_voice_notes_switched_off_answer_404(): void
    {
        config()->set('ai-client.dictation.voice_notes.enabled', false);

        $this->post('/ai/dictation/voice-note', ['audio' => $this->wav(2), 'surface' => 'porter'])->assertNotFound();
        $this->getJson('/ai/dictation/availability')->assertJsonPath('data.voice_note_available', false);
    }
}
