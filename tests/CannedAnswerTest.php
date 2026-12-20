<?php

namespace Shirahcan\AiClient\Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\AiClient;

/** A product can answer a task with a canned result (1.94.0): nothing is sent, nothing is spent, a pause does not apply. */
class CannedAnswerTest extends TestCase
{
    private MockHandler $mock;

    protected function tearDown(): void
    {
        AiClient::cannedWhen(null);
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
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['result' => ['real' => true], 'provider' => 'p']));
    }

    public function test_a_template_run_is_answered_by_its_key_and_sends_nothing_even_when_paused(): void
    {
        $seen = [];
        AiClient::cannedWhen(function (string $key, array $body) use (&$seen) {
            $seen[] = $key;

            return $key === 'extract.fields.vision' ? ['is_legible' => false] : null;
        });
        AiClient::pauseWhen(fn () => 'a test session');
        $client = $this->client($this->ok());

        $result = $client->runTask('extract.fields.vision', ['payload' => 'x']);

        $this->assertSame(['is_legible' => false], $result->array());
        $this->assertSame(AiClient::CANNED, $result->provider);
        $this->assertSame(AiClient::CANNED, $result->model);
        $this->assertSame(['extract.fields.vision'], $seen);
        $this->assertCount(1, $this->mock, 'nothing was sent');
    }

    public function test_a_generate_call_is_keyed_by_its_task_and_null_lets_it_through(): void
    {
        AiClient::cannedWhen(fn (string $key) => $key === 'summary' ? ['text' => 'canned'] : null);
        $client = $this->client($this->ok());

        $this->assertSame(['text' => 'canned'], $client->generateJson('summary', 'sys', 'prompt')->array());
        $this->assertCount(1, $this->mock);

        $this->assertSame(['real' => true], $client->generateJson('other', 'sys', 'prompt')->array());
        $this->assertCount(0, $this->mock, 'an unnamed task goes to the service');
    }
}
