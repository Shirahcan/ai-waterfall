<?php

namespace Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\AiClient;

/** 1.139.0: what a government form asks and holds (Portify plan shared-document-tools-2, 14). */
class FormReadTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    private function client(array ...$answers): AiClient
    {
        $stack = HandlerStack::create(new MockHandler(array_map(
            fn (array $a) => new Response(200, ['Content-Type' => 'application/json'], json_encode($a)), $answers)));
        $stack->push(Middleware::history($this->sent));

        return new AiClient('http://127.0.0.1:8007', 'test-key', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/']));
    }

    public function test_the_questions_come_back_and_values_only_when_asked_for(): void
    {
        $answer = ['dynamic' => true, 'fields' => [['field_id' => 'form1.A', 'type' => 'text']], 'sections' => [], 'questions' => []];
        $docs = $this->client($answer, $answer + ['values' => ['form1.A' => null]])->documents();

        $this->assertSame($answer + ['validated' => null, 'values' => null], $docs->readForm('%PDF-form')); // an older service: "cannot say"
        $this->assertStringEndsWith('/api/v1/documents/form/read', (string) $this->sent[0]['request']->getUri());
        $this->assertStringNotContainsString('name="values"', (string) $this->sent[0]['request']->getBody());

        $this->assertSame(['form1.A' => null], $docs->readForm('%PDF-form', ['form1.A'])['values']);
        $this->assertStringContainsString('["form1.A"]', (string) $this->sent[1]['request']->getBody());
    }

    public function test_whether_it_was_validated_is_yes_no_or_unknown(): void
    {
        $answer = ['dynamic' => true, 'fields' => [], 'sections' => [], 'questions' => []];
        $docs = $this->client($answer + ['validated' => true], $answer + ['validated' => false], $answer + ['validated' => null])->documents();

        $this->assertTrue($docs->readForm('%PDF-form')['validated']);
        $this->assertFalse($docs->readForm('%PDF-form')['validated']);
        $this->assertNull($docs->readForm('%PDF-form')['validated']);
    }

    public function test_an_answer_with_a_part_missing_is_not_an_empty_form(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->client(['dynamic' => true, 'fields' => [], 'sections' => []])->documents()->readForm('%PDF-form');
    }
}
