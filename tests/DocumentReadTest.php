<?php

namespace Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\DocumentValue;
use Shirahcan\AiClient\Exceptions\AiPausedException;

/** 1.113.0: named facts read out of a document (plan shared-document-tools-2-2026-12-26, part 07). */
class DocumentReadTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    private function client(array ...$answers): AiClient
    {
        $stack = HandlerStack::create(new MockHandler(array_map(fn ($a) => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($a)), $answers)));
        $stack->push(Middleware::history($this->sent));

        return new AiClient('http://127.0.0.1:8007', 'test-key', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/']));
    }

    public function test_a_document_is_read_and_waited_for(): void
    {
        $read = $this->client(
            ['id' => 'r1', 'status' => 'queued'],
            ['id' => 'r1', 'status' => 'ready', 'metadata' => ['pages' => 20, 'pages_read' => 12], 'values' => [
                'net_pay' => ['value' => 0, 'page' => 1, 'words' => 'Net pay: 0.00', 'sure' => 'high', 'check' => 'quoted'],
                'pay_date' => ['value' => '2026-04-03', 'page' => 1, 'words' => '03/04/2026', 'sure' => 'high', 'check' => 'quoted', 'or' => '2026-03-04'],
                'union' => ['value' => false, 'page' => 2, 'words' => 'Union: no', 'sure' => 'high', 'check' => 'quoted'],
                'employer' => null,
            ]],
        )->documents()->readAndWait('%PDF-', 'stub.pdf', [['key' => 'net_pay', 'kind' => 'number', 'means' => 'the net pay']]);

        $this->assertTrue($read->isReady());
        $this->assertSame(['net_pay' => 0, 'pay_date' => '2026-04-03', 'union' => false, 'employer' => null], $read->plain());
        $this->assertNull($read->get('employer'));
        $this->assertNull($read->get('never_asked'));
        $this->assertSame(['pay_date'], array_keys($read->needsALook()));
        $this->assertTrue($read->wasCutShort());
        $this->assertSame([0.95, 0.5], [$read->values['net_pay']->confidence(), $read->values['pay_date']->confidence()]);
        $this->assertSame([0.7, 0.45], [(new DocumentValue('x', sure: 'high'))->confidence(), (new DocumentValue('x'))->confidence()]);
        $this->assertSame(['/api/v1/documents/read', '/api/v1/documents/read/r1'], array_map(fn ($s) => $s['request']->getUri()->getPath(), $this->sent));
        $this->assertStringContainsString('"means":"the net pay"', (string) $this->sent[0]['request']->getBody());
    }

    public function test_a_named_set_and_a_fresh_read(): void
    {
        $read = $this->client(['id' => 'r2', 'status' => 'failed', 'error' => 'The document is locked with a password.', 'metadata' => ['because' => 'file']])
            ->documents()->readAndWait('%PDF-', '', 'passport', fresh: true);
        $this->assertSame([true, 'The document is locked with a password.', []], [$read->isFailed(), $read->error, $read->values]);
        $this->assertTrue($read->isTheFilesFault());
        $body = (string) $this->sent[0]['request']->getBody();
        $this->assertMatchesRegularExpression('/name="set".*passport.*name="fresh"/s', $body);
        $this->assertStringNotContainsString('name="fields"', $body);
    }

    public function test_one_that_takes_too_long_comes_back_pending(): void
    {
        $this->assertTrue($this->client(['id' => 'r3', 'status' => 'queued'])->documents()->readAndWait('x', 'a.pdf', 'permit', 0)->isPending());
    }

    public function test_a_test_walk_gets_its_stand_in_and_a_paused_person_costs_nothing(): void
    {
        $client = $this->client();
        try {
            AiClient::pauseWhen(fn () => 'a test walk');
            AiClient::cannedWhen(fn (string $key) => $key === 'shared.document.read_data' ? ['values' => ['expiry_date' => ['value' => '2025-06-30']]] : null);
            $read = $client->documents()->readAndWait('x', 'a.pdf', 'any_document');
            $this->assertSame([true, '2025-06-30', 'canned'], [$read->isReady(), $read->get('expiry_date'), $read->metadata['provider']]);

            AiClient::cannedWhen(null);
            $this->expectException(AiPausedException::class);
            $client->documents()->read('x', 'a.pdf', 'any_document');
        } finally {
            AiClient::cannedWhen(null);
            AiClient::pauseWhen(null);
            $this->assertSame([], $this->sent);
        }
    }

    public function test_the_named_sets(): void
    {
        $this->assertSame('passport', $this->client(['sets' => [['key' => 'passport', 'fields' => []]]])->documents()->fieldSets()[0]['key']);
    }
}
