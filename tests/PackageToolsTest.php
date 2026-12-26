<?php

namespace Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\AiClient;

/** 1.135.0: whole papers joined with titles, and one file made to fit (Portify plan shared-document-tools-2, 14b). */
class PackageToolsTest extends TestCase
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

    private function body(int $n): string
    {
        return (string) $this->sent[$n]['request']->getBody();
    }

    public function test_titles_go_along_and_the_files_to_keep_are_named(): void
    {
        $answer = ['pdf' => base64_encode('%PDF-all'), 'sha256' => hash('sha256', '%PDF-all'), 'pages' => 3, 'signed' => ['b.pdf'], 'forms' => []];
        $docs = $this->client($this->json(200, $answer), $this->json(200, $answer))->documents();

        $whole = $docs->whole([['name' => 'a.pdf', 'bytes' => '%PDF-a', 'title' => 'Index'], ['name' => 'b.pdf', 'bytes' => '%PDF-b', 'title' => 'Relevé']]);
        $this->assertSame([3, ['b.pdf'], []], [$whole->pages, $whole->signed, $whole->forms]);
        $this->assertStringContainsString('["Index","Relevé"]', $this->body(0));

        $docs->whole([['name' => 'a.pdf', 'bytes' => '%PDF-a']]);
        $this->assertStringNotContainsString('name="titles"', $this->body(1), 'without titles the request is as before');
    }

    public function test_one_file_is_made_to_fit(): void
    {
        $facts = ['format' => 'jpg', 'pages' => 1, 'original_bytes' => 900000, 'bytes' => 390000, 'fits' => true];
        $docs = $this->client(
            $this->json(202, ['id' => 's1', 'kind' => 'smaller', 'status' => 'queued']),
            $this->json(200, ['id' => 's1', 'kind' => 'smaller', 'status' => 'ready', 'format' => 'jpg', 'metadata' => $facts]),
            new Response(200, ['Content-Type' => 'image/jpeg'], 'small photo'),
        )->documents();

        $run = $docs->smallerAndWait('big photo', 'face.png', 400000);
        $this->assertSame($facts, $run->metadata);
        $this->assertStringContainsString('400000', $this->body(0));
        $this->assertSame('small photo', $docs->smallerFile('s1')['bytes']);
        $this->assertSame('/api/v1/documents/smaller/s1/file', $this->sent[2]['request']->getUri()->getPath());
    }
}
