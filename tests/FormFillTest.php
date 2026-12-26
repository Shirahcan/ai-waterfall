<?php

namespace Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\AiClient;

/** 1.140.0: answers written into a government form (Portify plan shared-document-tools-2, 14). */
class FormFillTest extends TestCase
{
    private const ANSWER = ['written' => ['form1.A'], 'nowhere' => ['form1.B'], 'not_a_choice' => [], 'too_long' => ['form1.A']];

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    private function client(array $answer): AiClient
    {
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode($answer))]));
        $stack->push(Middleware::history($this->sent));

        return new AiClient('http://127.0.0.1:8007', 'test-key', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/']));
    }

    public function test_the_filled_form_comes_back_with_what_did_not_go_in(): void
    {
        $made = $this->client(['file' => base64_encode('%PDF-filled')] + self::ANSWER)->documents()->fillForm('%PDF-form', ['form1.A' => 'Zoë', 'form1.B' => null]);

        $this->assertSame(['pdf' => '%PDF-filled', 'written' => ['form1.A'], 'nowhere' => ['form1.B'], 'notAChoice' => [], 'tooLong' => ['form1.A']], $made);
        $this->assertStringEndsWith('/api/v1/documents/form/fill', (string) $this->sent[0]['request']->getUri());
        $this->assertStringContainsString('{"form1.A":"Zo\u00eb","form1.B":null}', (string) $this->sent[0]['request']->getBody());
    }

    public function test_no_answers_is_still_an_object(): void
    {
        $this->client(['file' => base64_encode('%PDF-filled')] + self::ANSWER)->documents()->fillForm('%PDF-form', []);
        $this->assertStringContainsString("\r\n{}\r\n", (string) $this->sent[0]['request']->getBody());
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function broken(): array
    {
        return [
            'no file' => [self::ANSWER],
            'not a PDF' => [['file' => base64_encode('<html>')] + self::ANSWER],
            'no word on what is missing' => [['file' => base64_encode('%PDF-filled'), 'written' => []]],
        ];
    }

    #[DataProvider('broken')]
    public function test_a_part_missing_is_never_a_filled_form(array $answer): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->client($answer)->documents()->fillForm('%PDF-form', ['form1.A' => '1']);
    }
}
