<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Queue;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DetectDocumentLanguageJob;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DocumentLanguages;
use Shirahcan\AiClient\Laravel\DocumentLanguages\Languages;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DocumentLanguageSource;
use Shirahcan\AiClient\Laravel\DocumentLanguages\TranslatedViews;

/**
 * The shared translated-view flow (1.101.0, document-tools 07b1).
 *
 * ⚠ WHAT THIS GUARDS: the offer per language state (never checked / checking / same language / another language);
 * a reader's check queues the shared job once; start sends the stored source language and remembers the translation,
 * so a second click or viewer is not paid twice; a forgotten id starts again; a vanished file is reported, not sent;
 * the file is asked for as PDF pages; nothing started means no status and no file.
 */
class TranslatedViewsTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    /** @var array<string, ?array{bytes: string, name: string}> */
    public array $files = ['doc-fr' => ['bytes' => '%PDF-fr', 'name' => 'acte.pdf'], 'gone' => null];

    protected function getPackageProviders($app): array
    {
        return [AiClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        $test = $this;
        $this->app->instance(DocumentLanguageSource::class, new class($test) implements DocumentLanguageSource
        {
            public function __construct(private TranslatedViewsTest $test) {}

            public function bytes(string $ref): ?array
            {
                return $this->test->files[$ref] ?? null;
            }

            public function refs(): iterable
            {
                return array_keys($this->test->files);
            }
        });
    }

    private function answers(Response ...$responses): TranslatedViews
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(AiClient::class, new AiClient('http://127.0.0.1:8007', 'k', 60,
            new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/'])));

        return app(TranslatedViews::class);
    }

    private function answer(array $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
    }

    public function test_the_offer_follows_the_documents_language_state(): void
    {
        $views = $this->answers();
        $store = app(DocumentLanguages::class);

        $this->assertSame(['offer' => 'check', 'language' => null], $views->offer('doc-fr', 'en'), 'never checked');
        $store->queued('doc-fr');
        $this->assertSame('checking', $views->offer('doc-fr', 'en')['offer']);
        $store->remember('doc-fr', 'fr');
        $this->assertSame(['offer' => 'view', 'language' => 'fr'], $views->offer('doc-fr', 'en-CA'));
        $this->assertSame('none', $views->offer('doc-fr', 'fr')['offer'], 'a French reader is offered nothing');
        $store->failed('other', 'unreadable');
        $this->assertSame('check', $views->offer('other', 'en')['offer'], 'a failed check may be asked for again');
    }

    public function test_the_product_can_say_which_languages_are_offered(): void
    {
        config(['ai-client.document_languages.targets' => 'es']);
        try {
            Languages::offerWith(fn () => ['fr', 'en', 'xx']);
            $this->assertSame(['fr', 'en'], Languages::targets());
            $this->assertFalse(Languages::offers('es'));
            Languages::offerWith(fn () => null); // nothing said: the config
            $this->assertSame(['es'], Languages::targets());
        } finally {
            Languages::offerWith(null);
        }
    }

    public function test_a_readers_check_queues_the_shared_job_once(): void
    {
        Queue::fake();
        $views = $this->answers();

        $views->check('doc-fr');
        app(DocumentLanguages::class)->remember('doc-fr', 'fr');
        $views->check('doc-fr');

        Queue::assertPushed(DetectDocumentLanguageJob::class, 1);
    }

    public function test_start_sends_the_stored_language_and_a_second_click_is_not_paid_twice(): void
    {
        app(DocumentLanguages::class)->remember('doc-fr', 'fr');
        $views = $this->answers(
            $this->answer(['id' => 't1', 'status' => 'queued', 'target' => 'en'], 202),
            $this->answer(['id' => 't1', 'status' => 'working', 'target' => 'en']),
            $this->answer(['id' => 't1', 'status' => 'ready', 'target' => 'en', 'source_language' => 'fr']),
            new Response(200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="acte-en.pdf"'], '%PDF-en'),
        );

        $this->assertTrue($views->start('doc-fr', 'en')->isPending());
        $body = (string) $this->sent[0]['request']->getBody();
        $this->assertStringContainsString('name="source_language"', $body);
        $this->assertStringContainsString("fr\r\n", $body);

        $this->assertTrue($views->start('doc-fr', 'en-CA')->isPending(), 'the second click polls, it does not translate again');
        $this->assertSame('/api/v1/documents/translate/t1', $this->sent[1]['request']->getUri()->getPath());

        $this->assertTrue($views->status('doc-fr', 'en')->isReady());
        $file = $views->file('doc-fr', 'en');
        $this->assertSame('%PDF-en', $file['bytes']);
        $this->assertSame('format=pdf', $this->sent[3]['request']->getUri()->getQuery(), 'served as PDF pages');
    }

    public function test_a_scan_keeps_its_look_only_where_the_product_says_so(): void
    {
        $views = $this->answers($this->answer(['id' => 't1', 'status' => 'queued', 'target' => 'en'], 202),
            $this->answer(['id' => 't2', 'status' => 'ready', 'target' => 'es', 'metadata' => ['rewritten' => true, 'rewritten_as' => 'page']]));

        $this->assertFalse($views->start('doc-fr', 'en')->keptItsLook());
        $this->assertStringNotContainsString('rewrite_as', (string) $this->sent[0]['request']->getBody());

        config(['ai-client.document_languages.scans_keep_their_look' => true]);
        $this->assertTrue($views->start('doc-fr', 'es')->keptItsLook());
        $this->assertStringContainsString("name=\"rewrite_as\"", (string) $this->sent[1]['request']->getBody());
    }

    public function test_a_forgotten_translation_starts_again(): void
    {
        app(DocumentLanguages::class)->remember('doc-fr', 'fr');
        $views = $this->answers(
            $this->answer(['id' => 't1', 'status' => 'ready', 'target' => 'en'], 202),
            $this->answer(['message' => 'Not found'], 404),
            $this->answer(['id' => 't2', 'status' => 'ready', 'target' => 'en', 'cached' => true], 202),
        );

        $views->start('doc-fr', 'en');
        $again = $views->start('doc-fr', 'en');

        $this->assertSame(['t2', true], [$again->id, $again->cached]);
    }

    public function test_a_vanished_file_is_reported_and_nothing_started_has_no_status_or_file(): void
    {
        $views = $this->answers();

        $gone = $views->start('gone', 'en');

        $this->assertTrue($gone->isFailed());
        $this->assertSame('The file could not be fetched.', $gone->error);
        $this->assertSame([], $this->sent);
        $this->assertNull($views->status('doc-fr', 'en'));
        $this->assertNull($views->file('doc-fr', 'en'));
    }
}
