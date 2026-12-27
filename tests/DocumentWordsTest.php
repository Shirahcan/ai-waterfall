<?php

namespace Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\AiClient;

/** 1.144.0: any document's text, read and waited for. */
class DocumentWordsTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    private function client(array ...$answers): AiClient
    {
        $stack = HandlerStack::create(new MockHandler(array_map(fn ($a) => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($a)), $answers)));
        $stack->push(Middleware::history($this->sent));

        return new AiClient('http://127.0.0.1:8007', 'test-key', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/']));
    }

    public function test_a_document_is_read_and_its_pages_joined(): void
    {
        $words = $this->client(['id' => 'w1', 'status' => 'queued'], ['id' => 'w1', 'status' => 'working'], ['id' => 'w1', 'status' => 'ready', 'metadata' => ['total' => 3], 'pages' => [
            ['page' => 1, 'text' => " Amara Okafor\nWelder\n", 'read' => 'picture'], ['page' => 2, 'text' => '', 'read' => 'unread'], ['page' => 3, 'text' => 'Red Seal', 'read' => 'file'],
        ]])->documents()->wordsAndWait('x', 'cv.png', everyMs: 1);

        $this->assertTrue($words->isReady());
        $this->assertSame("Amara Okafor\nWelder\n\nRed Seal", $words->text());
        $this->assertSame(1, $words->unread());
        $this->assertSame(['/api/v1/documents/words', '/api/v1/documents/words/w1', '/api/v1/documents/words/w1'], array_map(fn ($s) => $s['request']->getUri()->getPath(), $this->sent));
    }

    public function test_a_file_nobody_can_open_is_not_an_outage(): void
    {
        $words = $this->client(['id' => 'w2', 'status' => 'failed', 'error' => 'Locked.', 'metadata' => ['because' => 'file']])->documents()->wordsAndWait('x', 'cv.pdf');
        $this->assertSame([true, false, ''], [$words->isTheFilesFault(), $words->isPending(), $words->text()]);
    }

    public function test_one_that_takes_too_long_comes_back_pending(): void
    {
        $this->assertTrue($this->client(['id' => 'w3', 'status' => 'queued'])->documents()->wordsAndWait('x', 'cv.pdf', 0)->isPending());
    }
}
