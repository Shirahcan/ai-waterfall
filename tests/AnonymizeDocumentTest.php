<?php

namespace Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\Exceptions\AiPausedException;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;

/** 1.95.0: the document anonymizer (plan document-anonymizer-2026-12-20, phase 08). */
class AnonymizeDocumentTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    protected function tearDown(): void
    {
        AiClient::pauseWhen(null);
        parent::tearDown();
    }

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

    public function test_submit_then_poll_then_download(): void
    {
        $client = $this->client(
            $this->json(202, ['id' => 'abc', 'status' => 'queued', 'cached' => false]),
            $this->json(200, ['id' => 'abc', 'status' => 'ready', 'metadata' => ['rewritten' => false, 'needs_review' => false, 'redaction_count' => 3]]),
            new Response(200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="cv-anonymized.pdf"'], '%PDF-x'),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-laid-out'),
        );
        $a = $client->anonymizer();

        $job = $a->submit('%PDF-orig', 'cv.pdf', hints: ['full_name' => 'John Doe', 'phone' => '']);
        $this->assertTrue($job->isPending());
        $done = $a->status($job->id);
        $this->assertTrue($done->isReady());
        $this->assertFalse($done->needsReview());
        $this->assertSame(['bytes' => '%PDF-x', 'content_type' => 'application/pdf', 'filename' => 'cv-anonymized.pdf'], $a->file('abc'));
        $this->assertSame('%PDF-laid-out', $a->file('abc', asPdf: true)['bytes']);
        $this->assertSame('format=pdf', $this->sent[3]['request']->getUri()->getQuery(), 'a Word result is asked for as pages');

        $body = (string) $this->sent[0]['request']->getBody();
        $this->assertSame('/api/v1/anonymize', $this->sent[0]['request']->getUri()->getPath());
        $this->assertStringContainsString('{"preset":"resume_standard"}', $body);
        $this->assertStringContainsString('{"full_name":"John Doe"}', $body, 'empty hints are not sent');
    }

    public function test_a_refusal_carries_the_services_reason(): void
    {
        $client = $this->client($this->json(422, ['error' => 'invalid_policy', 'message' => 'Unknown preset "x".']));
        try {
            $client->anonymizer()->submit('%PDF', 'cv.pdf', ['preset' => 'x']);
            $this->fail('expected a refusal');
        } catch (AiRequestRefusedException $e) {
            $this->assertSame('invalid_policy', $e->errorCode);
        }
    }

    public function test_a_paused_product_never_uploads(): void
    {
        AiClient::pauseWhen(fn () => 'a test session');
        $client = $this->client();
        $this->expectException(AiPausedException::class);
        $client->anonymizer()->submit('%PDF', 'cv.pdf');
    }
}
