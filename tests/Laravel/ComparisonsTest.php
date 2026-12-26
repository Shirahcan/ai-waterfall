<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\DocumentComparison;
use Shirahcan\AiClient\Laravel\Documents\Comparisons;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** 1.115.0: two versions of a document compared, for the one person who asked. */
class ComparisonsTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    protected function getPackageProviders($app): array
    {
        return [AiClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    private function comparisons(Response|array ...$answers): Comparisons
    {
        $stack = HandlerStack::create(new MockHandler(array_map(fn ($a) => $a instanceof Response ? $a
            : new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($a)), $answers)));
        $stack->push(Middleware::history($this->sent));

        return new Comparisons(new AiClient('http://127.0.0.1:8007', 'test-key', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/'])));
    }

    private const FILES = [['bytes' => 'one', 'name' => 'Agreement sent.docx'], ['bytes' => 'two', 'name' => 'Agreement signed.pdf']];

    public function test_it_is_started_followed_and_read_by_the_one_who_asked(): void
    {
        $found = ['same' => false, 'summary' => 'The fee goes up.', 'changes' => [['id' => 'c1', 'kind' => 'changed', 'says' => null]], 'unread' => ['before' => [], 'after' => [2]]];
        $comparisons = $this->comparisons(
            ['id' => 'run-1', 'status' => 'queued', 'metadata' => null],
            ['id' => 'run-1', 'status' => 'working', 'metadata' => ['steps' => 5, 'steps_done' => 2]],
            ['id' => 'run-1', 'status' => 'ready', 'metadata' => ['steps' => 5, 'steps_done' => 5], 'comparison' => $found],
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-after'),
        );
        $started = $comparisons->start('7', ...self::FILES, about: ['case' => 12], language: 'French');
        $id = $started['id'];
        $this->assertSame(['queued', null], [$started['status'], $started['comparison']]);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $id, 'it goes in an address as it is');
        $this->assertStringNotContainsString('run-1', $id);

        $working = $comparisons->state('7', $id);
        $this->assertSame(['working', 2, 5, ['before' => 'Agreement sent.docx', 'after' => 'Agreement signed.pdf']], [$working['status'], $working['step'], $working['steps'], $working['names']]);
        $this->assertSame($found, $comparisons->state('7', $id)['comparison']);
        $this->assertSame('%PDF-after', $comparisons->file('7', $id, 'after'));
        $this->assertSame(['case' => 12], $comparisons->about('7', $id));

        $this->assertMatchesRegularExpression('/name="before"; filename="Agreement sent.docx".*one.*name="after"; filename="Agreement signed.pdf".*two.*name="language".*French/s', (string) $this->sent[0]['request']->getBody());
        $this->assertSame('/api/v1/documents/compare/run-1/file?side=after', $this->sent[3]['request']->getUri()->getPath().'?'.$this->sent[3]['request']->getUri()->getQuery());
    }

    public function test_nobody_else_can_use_the_id_and_nothing_is_asked_of_the_service_for_them(): void
    {
        $comparisons = $this->comparisons(['id' => 'run-1', 'status' => 'queued']);
        $id = $comparisons->start('7', ...self::FILES)['id'];
        foreach ([fn () => $comparisons->state('8', $id), fn () => $comparisons->file('8', $id, 'before'), fn () => $comparisons->about('8', $id),
            fn () => $comparisons->state('7', 'run-1'), fn () => $comparisons->state('7', substr($id, 0, -4).'AAAA'), fn () => $comparisons->file('7', $id, 'other')] as $n => $try) {
            try {
                $try();
                $this->fail("try {$n} was answered");
            } catch (NotFoundHttpException) {
                $this->assertCount(1, $this->sent);
            }
        }
    }

    public function test_with_paid_ai_paused_it_is_compared_without_any(): void
    {
        $comparisons = $this->comparisons(['id' => 'a', 'status' => 'queued'], ['id' => 'b', 'status' => 'queued']);
        AiClient::pauseWhen(fn () => 'a test session');
        try {
            $comparisons->start('7', ...self::FILES);
        } finally {
            AiClient::pauseWhen(null);
        }
        $comparisons->start('7', ...self::FILES);
        $ai = array_map(fn ($s) => preg_match('/name="ai".*?\r\n\r\n(\d)/s', (string) $s['request']->getBody(), $m) ? $m[1] : null, $this->sent);
        $this->assertSame(['0', '1'], $ai);
    }

    public function test_one_the_service_has_deleted_says_so(): void
    {
        $comparisons = $this->comparisons(['id' => 'run-1', 'status' => 'queued'], new Response(404, [], '{"message":"No such document request for this product."}'));
        $id = $comparisons->start('7', ...self::FILES)['id'];
        $this->expectExceptionObject(new NotFoundHttpException('This comparison is no longer kept. Compare the two files again.'));
        $comparisons->state('7', $id);
    }

    public function test_nothing_changed_is_only_said_when_the_service_says_so(): void
    {
        $read = fn (array $answer) => DocumentComparison::fromAnswer($answer);
        $this->assertTrue($read(['status' => 'ready', 'comparison' => ['same' => true]])->nothingChanged());
        $this->assertFalse($read(['status' => 'ready', 'comparison' => ['same' => false, 'changes' => [], 'unread' => ['after' => [3]]]])->nothingChanged());
        $this->assertFalse($read(['status' => 'working'])->nothingChanged());
        $this->assertSame(['before' => [], 'after' => [3]], $read(['status' => 'ready', 'comparison' => ['unread' => ['after' => [3]]]])->unread());
    }
}
