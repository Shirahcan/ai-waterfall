<?php

namespace Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\Exceptions\AllProvidersFailedException;
use Shirahcan\AiClient\Redaction\TextAnonymizer;

/** 1.145.0: what a resume gives away, read twice. */
class PrivateDetailsTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    private function client(Response ...$answers): AiClient
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($this->sent));

        return new AiClient('http://127.0.0.1:8007', 'test-key', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/']));
    }

    private function answer(array $data): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['result' => $data, 'provider' => 'claude', 'model' => 'm']));
    }

    public function test_it_is_read_twice_and_both_finds_are_hidden_in_the_text(): void
    {
        $words = 'Welder at Acme Builders. Then Acme. Referee: Joy Bello.';
        $found = $this->client(
            $this->answer(['hide' => [['text' => 'Acme', 'kind' => 'organisation', 'say' => 'a company'], ['text' => 'Acme Builders', 'kind' => 'organisation', 'say' => 'a construction company'],
                ['text' => str_repeat('long ', 40), 'kind' => 'person']], 'skills' => ['Welding', 'welding', '']]),
            $this->answer(['hide' => [['text' => 'Joy Bello', 'kind' => 'person', 'say' => 'a friend'], ['text' => '[hidden] team', 'kind' => 'organisation']]]),
        )->documents()->privateDetails($words);

        $this->assertSame(['Acme', 'Acme Builders', 'Joy Bello'], array_column($found->hide, 'text'));
        $this->assertNull($found->hide[2]['say'], 'only an organisation has other words');
        $this->assertSame(['Welding'], $found->skills);
        $second = json_decode((string) $this->sent[1]['request']->getBody(), true)['vars']['words'];
        $this->assertSame('Welder at [hidden]. Then [hidden]. Referee: Joy Bello.', $second);
        $this->assertSame('Welder at a construction company. Then a company.',
            (new TextAnonymizer)->text($words, ['customDenyList' => $found->denyList()])->text);
    }

    public function test_a_second_reading_that_fails_is_never_half_an_answer(): void
    {
        $this->expectException(AllProvidersFailedException::class);
        $this->client($this->answer(['hide' => []]), new Response(503, ['Content-Type' => 'application/json'], '{"error":"all_providers_failed","failures":{"claude":"429"}}'))
            ->documents()->privateDetails('Welder');
    }
}
