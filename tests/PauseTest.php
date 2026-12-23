<?php

namespace Shirahcan\AiClient\Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\Exceptions\AiPausedException;
use Shirahcan\AiClient\Exceptions\AiUnavailableException;

/** A product can pause paid AI (2026-12-04): nothing is sent, and callers see the error they already fall back from. */
class PauseTest extends TestCase
{
    private MockHandler $mock;

    protected function tearDown(): void
    {
        AiClient::pauseWhen(null);
    }

    private function client(Response ...$responses): AiClient
    {
        $this->mock = new MockHandler($responses);

        return new AiClient('http://127.0.0.1:8007', 'test-key', 60,
            new Guzzle(['handler' => HandlerStack::create($this->mock), 'base_uri' => 'http://127.0.0.1:8007/']));
    }

    private function ok(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['text' => 'hi', 'trail' => []]));
    }

    public function test_a_paused_call_sends_nothing_and_is_an_unavailable_error(): void
    {
        AiClient::pauseWhen(fn () => 'a test session');
        $client = $this->client($this->ok());
        try {
            $client->generateText('task', 'sys', 'prompt');
            $this->fail('Expected a pause.');
        } catch (AiPausedException $e) {
            $this->assertInstanceOf(AiUnavailableException::class, $e);
            $this->assertSame('a test session', $e->reason());
        }
        $this->assertCount(1, $this->mock, 'nothing was sent');
    }

    public function test_no_reason_lets_the_call_through(): void
    {
        AiClient::pauseWhen(fn () => null);
        $this->client($this->ok())->generateText('task', 'sys', 'prompt');
        $this->assertCount(0, $this->mock);
    }

    public function test_a_paid_generic_post_is_paused_and_an_admin_post_is_not(): void
    {
        AiClient::pauseWhen(fn () => 'a demo');
        $client = $this->client(new Response(200, [], '{}'));
        $client->postJson('api/v1/admin/kill', []);
        $this->assertCount(0, $this->mock);
        $this->expectException(AiPausedException::class);
        $client->postJson('api/v1/research/run', []);
    }

    public function test_a_picture_of_a_page_is_never_paused_and_any_other_render_is(): void
    {
        AiClient::pauseWhen(fn () => 'a test session');
        $client = $this->client(new Response(200, [], '{}'));

        $client->postJson('api/v1/render/snapshot', ['url' => 'https://example.test/card']);
        $this->assertCount(0, $this->mock, 'sent: a browser takes it and no model runs');

        $this->expectException(AiPausedException::class);
        $client->postJson('api/v1/render/article', []);
    }

    public function test_storing_a_conversation_turn_or_its_rating_is_never_paused(): void
    {
        AiClient::pauseWhen(fn () => 'a test session');
        $client = $this->client(new Response(200, [], '{}'), new Response(200, [], '{}'));

        $client->postJson('api/v1/conversations/'.self::THREAD.'/turns', ['role' => 'user', 'content' => 'hi']);
        $client->postJson('api/v1/conversations/'.self::THREAD.'/turns/'.self::THREAD.'/feedback', ['sentiment' => 'positive']);

        $this->assertCount(0, $this->mock, 'both were sent: storing a turn calls no model');
    }

    public function test_a_question_stored_while_paused_asks_for_no_name_and_any_other_turn_says_nothing(): void
    {
        $sent = [];
        $stack = HandlerStack::create(new MockHandler(array_map(
            fn () => new Response(201, [], json_encode(['turn' => ['id' => self::THREAD, 'role' => 'user', 'body' => 'hi']])), range(1, 3))));
        $stack->push(\GuzzleHttp\Middleware::history($sent));
        $client = new AiClient('http://127.0.0.1:8007', 'test-key', 60,
            new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/']));
        $body = function (int $i) use (&$sent): array {
            return json_decode((string) $sent[$i]['request']->getBody(), true);
        };

        AiClient::pauseWhen(fn () => 'a test session');
        $client->conversations()->append(self::THREAD, 'user', 'hi');
        $client->conversations()->append(self::THREAD, 'assistant', 'hello');
        AiClient::pauseWhen(fn () => null);
        $client->conversations()->append(self::THREAD, 'user', 'hi');

        $this->assertTrue($body(0)['unnamed'], 'a paused person: the seed title stays');
        $this->assertArrayNotHasKey('unnamed', $body(1));
        $this->assertArrayNotHasKey('unnamed', $body(2), 'a real person: named as before');
    }

    private const THREAD = '01a29569-a83a-7c87-88e1-9e198b81ee22';
}
