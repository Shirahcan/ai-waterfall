<?php

namespace Shirahcan\AiClient\Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\Exceptions\AllProvidersFailedException;

/** Text to speech through the vault (1.84): the text goes as JSON, the audio comes back whole. */
class SpeakTest extends TestCase
{
    /** @var array<int, Request> */
    private array $sent = [];

    private function client(array $responses): AiClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(function (callable $handler) {
            return function (Request $request, array $options) use ($handler) {
                $this->sent[] = $request;

                return $handler($request, $options);
            };
        });

        return new AiClient(baseUrl: 'http://127.0.0.1:8007', trustKey: 'k', http: new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/']));
    }

    public function test_the_text_goes_as_json_and_the_audio_comes_back(): void
    {
        $out = $this->client([new Response(200, ['Content-Type' => 'audio/mpeg', 'X-Speech-Provider' => 'openai', 'X-Speech-Characters' => '23'], 'ID3-bytes')])
            ->speak('The client pays by card', 'nova', 'porter.demo_narration');

        $this->assertSame(['audio' => 'ID3-bytes', 'mime' => 'audio/mpeg', 'provider' => 'openai', 'characters' => 23, 'voice' => '', 'cache' => '', 'hash' => ''], $out);
        $this->assertSame('/api/v1/speak', $this->sent[0]->getUri()->getPath());
        $this->assertSame(['task' => 'porter.demo_narration', 'text' => 'The client pays by card', 'voice' => 'nova', 'format' => 'mp3'], json_decode((string) $this->sent[0]->getBody(), true));
    }

    public function test_speed_and_a_pinned_provider_ride_and_the_cache_verdict_comes_back(): void
    {
        $out = $this->client([new Response(200, [
            'Content-Type' => 'audio/wav', 'X-Speech-Provider' => 'kokoro', 'X-Speech-Characters' => '8', 'X-Speech-Voice' => 'af_bella',
            'X-Speech-Cache' => 'HIT', 'X-Speech-Hash' => str_repeat('c', 64),
        ], 'RIFF')])->speak('Welcome.', 'narrator_warm', 'porter.demo_narration', 'mp3', 1.1, 'kokoro');

        $this->assertSame(['kokoro', 'af_bella', 'HIT', str_repeat('c', 64)], [$out['provider'], $out['voice'], $out['cache'], $out['hash']]);
        $this->assertSame(['task' => 'porter.demo_narration', 'text' => 'Welcome.', 'voice' => 'narrator_warm', 'format' => 'mp3', 'speed' => 1.1, 'pin_provider' => 'kokoro'],
            json_decode((string) $this->sent[0]->getBody(), true));
    }

    public function test_the_fake_answers_hit_for_a_sentence_it_already_spoke(): void
    {
        $fake = new \Shirahcan\AiClient\FakeAiClient;
        $this->assertSame('MISS', $fake->speak('Hi  there', 'narrator_warm', 't')['cache']);
        $this->assertSame('HIT', $fake->speak('Hi there', 'narrator_warm', 't')['cache']);
        $this->assertSame('MISS', $fake->speak('Hi there', 'narrator_warm', 't', 'mp3', 1.2)['cache']);
        $this->assertSame('kokoro', $fake->speak('Hi there', 'narrator_warm', 't', 'mp3', 1.0, 'kokoro')['provider']);
    }

    public function test_a_service_refusal_is_raised(): void
    {
        $this->expectException(AllProvidersFailedException::class);
        $this->client([new Response(502, ['Content-Type' => 'application/json'], json_encode(['error' => 'all_providers_failed', 'message' => 'Every available speech credential refused or failed.', 'attempts' => []]))])
            ->speak('Hi', 'nova', 't');
    }

    public function test_the_voices_and_whether_this_product_may_speak(): void
    {
        $out = $this->client([new Response(200, ['Content-Type' => 'application/json'], json_encode(['available' => false, 'reason' => 'No speech credential.', 'voices' => [['id' => 'nova', 'label' => 'Nova']]]))])->speechVoices();

        $this->assertSame(['available' => false, 'reason' => 'No speech credential.', 'voices' => [['id' => 'nova', 'label' => 'Nova', 'kind' => 'voice']]], $out);
        $this->assertSame('/api/v1/speak/voices', $this->sent[0]->getUri()->getPath());
    }

    public function test_a_profile_says_what_each_provider_speaks_it_in(): void
    {
        $out = $this->client([new Response(200, ['Content-Type' => 'application/json'], json_encode(['available' => true, 'voices' => [
            ['id' => 'narrator_warm', 'label' => 'Warm', 'kind' => 'profile', 'providers' => ['kokoro'], 'provider_voices' => ['kokoro' => 'af_bella']],
        ]]))])->speechVoices();

        // 1.92: a profile also says what it sounds like; unsaid = null.
        $this->assertSame([['id' => 'narrator_warm', 'label' => 'Warm', 'kind' => 'profile', 'provider_voices' => ['kokoro' => 'af_bella'],
            'gender' => null, 'accent' => null, 'language' => null, 'description' => null]], $out['voices']);
    }

    public function test_name_returns_the_short_title(): void
    {
        $out = $this->client([new Response(200, ['Content-Type' => 'application/json'], json_encode(['title' => 'Client payment options']))])
            ->name('Show a client paying three ways', 'porter.work_title');

        $this->assertSame('Client payment options', $out);
        $this->assertSame('/api/v1/name', $this->sent[0]->getUri()->getPath());
    }
}
