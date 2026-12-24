<?php

namespace Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\Exceptions\AiUnavailableException;
use Shirahcan\AiClient\FilledDocument;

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

    public function test_answers_are_set_and_the_fingerprint_catches_a_changed_copy(): void
    {
        $answer = ['pdf' => base64_encode('%PDF-filled'), 'sha256' => hash('sha256', '%PDF-filled'), 'tight' => ['b1'], 'pages' => 2, 'record_pages' => 1];
        $documents = $this->client($this->json(200, $answer), $this->json(200, ['pdf' => base64_encode('%PDF-cut')] + $answer),
            $this->json(422, ['error' => 'cannot_fill', 'message' => 'b7: there is no such page.']))->documents();
        $filled = $documents->fillPlaces('%PDF-fixed', [['id' => 'b1', 'value' => 'Zoë']], ['title' => 'Signing record']);
        $this->assertSame(['%PDF-filled', ['b1'], 1], [$filled->pdf, $filled->tight, $filled->recordPages]);
        $this->assertStringContainsString('Zoë', (string) $this->sent[0]['request']->getBody());
        $this->assertTrue(FilledDocument::isUnchanged('%PDF-filled', $filled->sha256));
        $this->assertFalse(FilledDocument::isUnchanged('%PDF-filled ', $filled->sha256));
        $this->assertFalse(FilledDocument::isUnchanged('%PDF-filled', ''));

        foreach (['did not arrive whole', 'b7: there is no such page.'] as $said) {
            try {
                $documents->fillPlaces('%PDF-fixed', []);
                $this->fail('It should have been refused.');
            } catch (AiUnavailableException $e) {
                $this->assertStringContainsString($said, $e->getMessage());
            }
        }
    }

    public function test_a_prepared_pdf_becomes_a_form_and_an_office_file_becomes_pages(): void
    {
        $answer = ['pdf' => base64_encode('%PDF-form'), 'sha256' => hash('sha256', '%PDF-form'), 'fields' => 3, 'left_out' => ['b9']];
        $documents = $this->client($this->json(200, $answer), $this->json(200, $answer))->documents();
        $form = $documents->formPdf('%PDF-fixed', [['id' => 'b1', 'label' => 'Prénom']]);
        $this->assertSame(['%PDF-form', 3, ['b9']], [$form->pdf, $form->fields, $form->leftOut]);
        $this->assertStringContainsString('Prénom', (string) $this->sent[0]['request']->getBody());
        $this->assertSame('%PDF-form', $documents->asPdf('PK', 'budget.xlsx'));
        $this->assertStringContainsString('filename="budget.xlsx"', (string) $this->sent[1]['request']->getBody());
    }

    public function test_while_ai_is_paused_nothing_is_read_but_answers_are_still_set(): void
    {
        $documents = $this->client($this->json(200, ['pdf' => base64_encode('%PDF-f'), 'sha256' => hash('sha256', '%PDF-f')]))->documents();
        AiClient::pauseWhen(fn () => 'a test walk');
        try {
            $this->assertSame('%PDF-f', $documents->fillPlaces('%PDF-fixed', [])->pdf);
            $this->expectException(AiUnavailableException::class);
            $documents->fillable('%PDF-orig', 'agreement.pdf');
        } finally {
            AiClient::pauseWhen(null);
        }
    }

    public function test_page_pictures_are_by_page_number(): void
    {
        $documents = $this->client($this->json(200, ['total' => 12, 'pictures' => [['page' => 10, 'jpeg' => base64_encode('J10')], ['page' => 11, 'jpeg' => base64_encode('J11')]]]),
            $this->json(200, ['total' => 12, 'pictures' => []]))->documents();
        $this->assertSame([10 => 'J10', 11 => 'J11'], $documents->pagePictures('%PDF-fixed', 10));
        $this->assertSame([], $documents->pagePictures('%PDF-fixed', 20));
        $this->assertStringEndsWith('v1/documents/page-pictures', $this->sent[0]['request']->getUri()->getPath());
    }

    public function test_a_second_look_sends_the_layout_as_it_is_now_and_brings_back_suggestions(): void
    {
        $documents = $this->client(
            $this->json(202, ['id' => 'r1', 'kind' => 'fillable_revision', 'status' => 'queued']),
            $this->json(200, ['id' => 'r1', 'kind' => 'fillable_revision', 'status' => 'ready', 'metadata' => ['looked' => 'partly'],
                'proposal' => ['changes' => [['do' => 'remove', 'id' => 'b2', 'why' => 'Asked for.']], 'roles' => [['key' => 'witness', 'name' => 'Witness']], 'notes' => ['There is no section 9.']]]),
        )->documents();
        $this->assertTrue($documents->reviseFillable('%PDF-fixed', [['key' => 'client', 'name' => 'Client']], [['id' => 'b2', 'page' => 0]],
            'Remove the café line', ['phone' => 'a phone number'], 'lease.docx')->run->isPending());
        $body = (string) $this->sent[0]['request']->getBody();
        foreach (['{"roles":[{"key":"client","name":"Client"}],"blanks":[{"id":"b2","page":0}]}', 'Remove the café line', '{"phone":"a phone number"}', 'lease.docx'] as $sent) {
            $this->assertStringContainsString($sent, $body);
        }
        $got = $documents->revisionStatus('r1');
        $this->assertSame(['partly', 'b2', 'witness', ['There is no section 9.']], [$got->looked, $got->changes[0]['id'], $got->roles[0]['key'], $got->notes]);
        $this->assertSame('/api/v1/documents/fillable-revisions/r1', $this->sent[1]['request']->getUri()->getPath());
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
