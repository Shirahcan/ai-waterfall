<?php

namespace Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\AiClient;

/** 1.98.0: a document's language (plan document-tools-2026-12-21, phase 02). */
class DocumentLanguageTest extends TestCase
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

    public function test_submit_then_poll(): void
    {
        $client = $this->client(
            $this->json(202, ['id' => 'l1', 'status' => 'queued', 'language' => null, 'cached' => false]),
            $this->json(200, ['id' => 'l1', 'status' => 'ready', 'language' => 'fr', 'confidence' => 0.97, 'source' => 'scan']),
        );
        $docs = $client->documents();

        $check = $docs->language('%PDF-scan', 'lettre.pdf');
        $this->assertTrue($check->isPending());
        $this->assertFalse($check->differsFrom('en'), 'nothing is offered before the answer is in');
        $this->assertSame('/api/v1/documents/language', $this->sent[0]['request']->getUri()->getPath());
        $this->assertStringContainsString('filename="lettre.pdf"', (string) $this->sent[0]['request']->getBody());

        $done = $docs->languageStatus('l1');
        $this->assertSame(['fr', 'scan'], [$done->language, $done->source]);
        $this->assertTrue($done->differsFrom('en'));
        $this->assertTrue($done->differsFrom('en-CA'));
        $this->assertFalse($done->differsFrom('fr-CA'), 'a French reader is offered nothing');
        $this->assertSame('/api/v1/documents/language/l1', $this->sent[1]['request']->getUri()->getPath());
    }

    public function test_translate_then_poll_then_download(): void
    {
        $client = $this->client(
            $this->json(202, ['id' => 't1', 'status' => 'queued', 'target' => 'en', 'source_language' => 'fr', 'cached' => false]),
            $this->json(200, ['id' => 't1', 'status' => 'ready', 'target' => 'en', 'source_language' => 'fr',
                'metadata' => ['rewritten' => true, 'rewritten_because' => 'scan', 'needs_review' => false]]),
            new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="lettre-en.pdf"'], '%PDF-en'),
        );
        $docs = $client->documents();

        $job = $docs->translate('%PDF-fr', 'lettre.pdf', 'en', 'fr');
        $this->assertTrue($job->isPending());
        $body = (string) $this->sent[0]['request']->getBody();
        $this->assertStringContainsString('name="target"', $body);
        $this->assertStringContainsString('name="source_language"', $body);
        $done = $docs->translationStatus('t1');
        $this->assertTrue($done->isReady() && $done->wasRewritten() && ! $done->needsReview());
        $this->assertSame('fr', $done->sourceLanguage);
        $this->assertSame(['bytes' => '%PDF-en', 'content_type' => 'application/pdf', 'filename' => 'lettre-en.pdf'], $docs->translationFile('t1'));
        $this->assertSame('/api/v1/documents/translate/t1/file', $this->sent[2]['request']->getUri()->getPath());
    }

    public function test_edit_then_poll_then_download(): void
    {
        $client = $this->client(
            $this->json(202, ['id' => 'e1', 'kind' => 'edit', 'status' => 'queued']),
            $this->json(200, ['id' => 'e1', 'kind' => 'edit', 'status' => 'ready', 'format' => 'pdf', 'result_mime' => 'application/pdf',
                'metadata' => ['operations' => [['index' => 0, 'op' => 'replace', 'status' => 'applied', 'count' => 1],
                    ['index' => 1, 'op' => 'fill', 'status' => 'not_found', 'count' => 0]]]]),
            new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/pdf'], '%PDF-edited'),
        );
        $docs = $client->documents();

        $run = $docs->edit('%PDF-form', 'form.pdf', [['op' => 'replace', 'find' => 'a', 'with' => 'b'], ['op' => 'fill', 'field' => 'Name', 'value' => 'Ana']]);
        $this->assertTrue($run->isPending());
        $this->assertSame('/api/v1/documents/edit', $this->sent[0]['request']->getUri()->getPath());
        $this->assertStringContainsString('"field":"Name"', (string) $this->sent[0]['request']->getBody());
        $done = $docs->editStatus('e1');
        $this->assertTrue($done->isReady());
        $this->assertSame(['applied' => [0], 'not_found' => [1]], $done->operationsByStatus());
        $this->assertSame('%PDF-edited', $docs->editFile('e1')['bytes']);
        $this->assertSame('/api/v1/documents/edit/e1/file', $this->sent[2]['request']->getUri()->getPath());
    }

    public function test_generate_sends_the_logo_as_base64_and_a_draft(): void
    {
        $client = $this->client($this->json(202, ['id' => 'g1', 'kind' => 'generate', 'status' => 'queued', 'template' => 'cover_letter', 'format' => 'docx']));
        $run = $client->documents()->generate('cover_letter', 'docx', ['signer' => ['name' => 'Ana Lima']], 'Dear Hiring Manager, ...',
            ['name' => 'Lima Immigration', 'logo' => "\x89PNG-bytes"]);
        $this->assertSame('cover_letter', $run->template);
        $sent = json_decode((string) $this->sent[0]['request']->getBody(), true);
        $this->assertSame('/api/v1/documents/generate', $this->sent[0]['request']->getUri()->getPath());
        $this->assertSame(base64_encode("\x89PNG-bytes"), $sent['branding']['logo']);
        $this->assertSame('Dear Hiring Manager, ...', $sent['draft']);
        $this->assertSame('Ana Lima', $sent['fields']['signer']['name']);
    }

    public function test_unknown_language_offers_nothing(): void
    {
        $check = $this->client($this->json(200, ['id' => 'l2', 'status' => 'ready', 'language' => null, 'source' => 'blank', 'cached' => true]))
            ->documents()->language('%PDF-blank', 'blank.pdf');
        $this->assertTrue($check->isReady() && $check->cached);
        $this->assertFalse($check->differsFrom('en'));
    }
}
