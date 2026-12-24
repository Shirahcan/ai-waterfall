<?php

namespace Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\AiClient;

/** 1.108.0: any upload made fillable (Portify plan fillable-documents-2026-12-24, phase 02b). */
class FillableDocumentTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    private function client(Response ...$responses): AiClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        return new AiClient('http://127.0.0.1:8007', 'test-key', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/']));
    }

    private function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
    }

    public function test_send_then_poll_then_download(): void
    {
        $documents = $this->client(
            $this->json(202, ['id' => 'abc', 'kind' => 'fillable', 'status' => 'queued']),
            $this->json(200, ['id' => 'abc', 'kind' => 'fillable', 'status' => 'ready', 'metadata' => ['named' => 'ai', 'to_place' => 1],
                'fillable' => ['pages' => [['width' => 612, 'height' => 792, 'scanned' => false]], 'roles' => [['key' => 'client', 'name' => 'Client']],
                    'blanks' => [['id' => 'b1', 'place' => 'measured'], ['id' => 'm1_2', 'place' => 'check']], 'ignored' => [['id' => 'b2']]]]),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-fixed'),
        )->documents();

        $queued = $documents->fillable('%PDF-orig', 'agreement.pdf', [['key' => 'client', 'name' => 'Client']], ['client_name' => 'full legal name']);
        $this->assertTrue($queued->run->isPending());
        $this->assertSame([], $queued->blanks);
        $body = (string) $this->sent[0]['request']->getBody();
        $this->assertStringContainsString('{"client_name":"full legal name"}', $body);
        $this->assertStringContainsString('[{"key":"client","name":"Client"}]', $body);

        $ready = $documents->fillableStatus('abc');
        $this->assertTrue($ready->run->isReady());
        $this->assertSame(['ai', 'Client', ['m1_2'], 1], [$ready->named, $ready->roles[0]['name'], array_column($ready->toPlace(), 'id'), count($ready->ignored)]);
        $this->assertSame('%PDF-fixed', $documents->fillableFile('abc')['bytes']);
        $this->assertSame('/api/v1/documents/fillable/abc/file', $this->sent[2]['request']->getUri()->getPath());
    }
}
