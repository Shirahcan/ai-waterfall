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
use Shirahcan\AiClient\Laravel\DocumentLanguages\DocumentLanguageSource;
use Shirahcan\AiClient\Laravel\DocumentLanguages\StoredLanguage;

/**
 * The shared detect job and backfill (1.100.0, document-tools 07a1).
 *
 * ⚠ WHAT THIS GUARDS: a cached or text answer is kept at once; a queued check is polled by re-queueing, never by holding
 * a worker; a vanished file or an ai-service failure is recorded, never guessed; polling stops; a ready document is
 * never sent again; and the backfill is idempotent, honours --dry-run, --limit, and refuses when no source is wired.
 */
class DetectDocumentLanguageJobTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    /** @var array<string, ?array{bytes: string, name: string}> */
    private array $files = [];

    protected function getPackageProviders($app): array
    {
        return [AiClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('ai-client.document_languages.queue', 'documents');
        $app['config']->set('ai-client.document_languages.polls', 2);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        $this->files = ['doc-1' => ['bytes' => '%PDF-1', 'name' => 'lettre.pdf'], 'doc-2' => ['bytes' => '%PDF-2', 'name' => 'b.pdf'], 'gone' => null];
        $test = $this;
        $this->app->instance(DocumentLanguageSource::class, new class($test) implements DocumentLanguageSource
        {
            public function __construct(private DetectDocumentLanguageJobTest $test) {}

            public function bytes(string $ref): ?array
            {
                return $this->test->fileFor($ref);
            }

            public function refs(): iterable
            {
                yield from ['doc-1', 'doc-2', 'gone', 'doc-1'];
            }
        });
    }

    public function fileFor(string $ref): ?array
    {
        return $this->files[$ref] ?? null;
    }

    private function answers(array ...$bodies): void
    {
        $stack = HandlerStack::create(new MockHandler(array_map(
            fn ($b) => new Response(200, ['Content-Type' => 'application/json'], json_encode($b)), $bodies)));
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(AiClient::class, new AiClient('http://127.0.0.1:8007', 'k', 60,
            new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/'])));
    }

    private function detect(string $ref, int $poll = 0): void
    {
        $this->app->call([new DetectDocumentLanguageJob($ref, $poll), 'handle']);
    }

    public function test_a_ready_answer_is_kept_at_once(): void
    {
        Queue::fake();
        $this->answers(['id' => 'l1', 'status' => 'ready', 'language' => 'fr', 'confidence' => 1, 'source' => 'text', 'cached' => true]);

        $this->detect('doc-1');

        $kept = app(DocumentLanguages::class)->for('doc-1');
        $this->assertSame([StoredLanguage::READY, 'fr', 'text'], [$kept->status, $kept->language, $kept->source]);
        Queue::assertNothingPushed();
        $this->assertSame('documents', (new DetectDocumentLanguageJob('x'))->queue);
    }

    public function test_a_queued_check_is_polled_by_requeueing_then_kept(): void
    {
        Queue::fake();
        $this->answers(
            ['id' => 'l1', 'status' => 'queued'],
            ['id' => 'l1', 'status' => 'ready', 'language' => 'ar', 'confidence' => 0.8, 'source' => 'scan'],
        );

        $this->detect('doc-1');
        $this->assertSame(StoredLanguage::PENDING, app(DocumentLanguages::class)->for('doc-1')->status);
        Queue::assertPushed(DetectDocumentLanguageJob::class, fn ($j) => $j->ref === 'doc-1' && $j->poll === 1);

        $this->detect('doc-1', 1);
        $this->assertSame('/api/v1/documents/language/l1', $this->sent[1]['request']->getUri()->getPath(), 'polled, not re-sent');
        $this->assertSame(['ar', 'scan'], [app(DocumentLanguages::class)->for('doc-1')->language, app(DocumentLanguages::class)->for('doc-1')->source]);
    }

    public function test_polling_stops_and_counts_as_failed(): void
    {
        Queue::fake();
        $this->answers(['id' => 'l1', 'status' => 'queued'], ['id' => 'l1', 'status' => 'working']);

        $this->detect('doc-1');
        $this->detect('doc-1', 2);

        $kept = app(DocumentLanguages::class)->for('doc-1');
        $this->assertSame([StoredLanguage::FAILED, 1], [$kept->status, $kept->attempts]);
        $this->assertStringContainsString('in time', $kept->error);
    }

    public function test_a_vanished_file_or_an_outage_is_recorded_never_guessed(): void
    {
        $this->answers(['id' => '', 'status' => 'failed', 'error' => 'The file could not be read.']);

        $this->detect('gone');
        $this->assertSame([StoredLanguage::FAILED, 'The file could not be fetched.'], [app(DocumentLanguages::class)->for('gone')->status, app(DocumentLanguages::class)->for('gone')->error]);
        $this->assertSame([], $this->sent, 'nothing was sent for a missing file');

        $this->detect('doc-1');
        $this->assertSame(StoredLanguage::FAILED, app(DocumentLanguages::class)->for('doc-1')->status);
        $this->assertNull(app(DocumentLanguages::class)->for('doc-1')->language);

        $this->answers();
        $this->detect('doc-2');
        $this->assertStringContainsString('could not be made', app(DocumentLanguages::class)->for('doc-2')->error);
    }

    public function test_a_ready_document_is_never_sent_again(): void
    {
        $this->answers();
        app(DocumentLanguages::class)->remember('doc-1', 'en', 0.9);

        $this->detect('doc-1');

        $this->assertSame([], $this->sent);
    }

    public function test_the_backfill_is_idempotent_and_honours_dry_run_and_limit(): void
    {
        Queue::fake();
        app(DocumentLanguages::class)->remember('doc-2', 'en', 1.0, 'text');

        $this->artisan('ai:documents-detect-language', ['--dry-run' => true, '--chunk' => 2])
            ->expectsOutputToContain('Would queue 2 of 4')->assertSuccessful();
        Queue::assertNothingPushed();

        $this->artisan('ai:documents-detect-language', ['--chunk' => 2, '--limit' => 1])->assertSuccessful();
        Queue::assertPushed(DetectDocumentLanguageJob::class, 1);

        $this->artisan('ai:documents-detect-language', ['--chunk' => 2])->assertSuccessful();
        $this->artisan('ai:documents-detect-language', ['--chunk' => 2])->expectsOutputToContain('Queued 0 of 4')->assertSuccessful();
        Queue::assertPushed(DetectDocumentLanguageJob::class, 2);
    }

    public function test_old_answers_from_a_text_are_checked_again_but_never_a_persons_or_an_ai_read(): void
    {
        Queue::fake();
        $store = app(DocumentLanguages::class);
        $this->travelTo('2026-12-23 03:00:00');
        $store->remember('doc-1', null, 0.4, 'text');      // could not be told
        $store->remember('doc-2', 'en', 0.9, 'text');      // told, maybe wrongly
        $store->remember('gone', 'fr', 0.9, 'read');       // the product's own AI read
        $this->travelTo('2026-12-23 04:00:00');
        $store->forget('doc-2');                           // never checked: a scan here would cost an AI read
        $this->artisan('ai:documents-detect-language', ['--text-before' => '2026-12-23 03:16', '--dry-run' => true])
            ->expectsOutputToContain('Would queue 1 of 4')->assertSuccessful();
        $this->travelTo('2026-12-23 03:00:00');
        $store->remember('doc-2', 'en', 0.9, 'text');
        $this->travelTo('2026-12-23 04:00:00');
        $run = ['--text-before' => '2026-12-23 03:16'];

        $this->artisan('ai:documents-detect-language')->expectsOutputToContain('Queued 0 of 4')->assertSuccessful();
        $this->artisan('ai:documents-detect-language', $run + ['--dry-run' => true])->expectsOutputToContain('Would queue 2 of 4')->assertSuccessful();
        $this->assertTrue($store->for('doc-1')->isReady());

        $store->correct('doc-2', 'es', 'someone');
        $this->assertFalse($store->recheck('doc-2', now()), 'a person answered between the count and the run');
        $this->artisan('ai:documents-detect-language', $run)->expectsOutputToContain('Queued 1 of 4')->assertSuccessful();
        Queue::assertPushed(DetectDocumentLanguageJob::class, fn ($job) => $job->ref === 'doc-1');
        Queue::assertPushed(DetectDocumentLanguageJob::class, 1);
        $this->assertSame(['es', 'fr'], [$store->for('doc-2')->language, $store->for('gone')->language]);

        $store->remember('doc-1', 'fr', 0.9, 'text');      // the new answer is newer than the time given
        $this->artisan('ai:documents-detect-language', $run)->expectsOutputToContain('Queued 0 of 4')->assertSuccessful();
        $this->artisan('ai:documents-detect-language', ['--text-before' => 'soon-ish'])->expectsOutputToContain('not a time')->assertFailed();
    }

    public function test_the_backfill_refuses_when_no_source_is_wired(): void
    {
        $this->app->forgetInstance(DocumentLanguageSource::class);
        unset($this->app[DocumentLanguageSource::class]);

        $this->artisan('ai:documents-detect-language')->expectsOutputToContain('No DocumentLanguageSource')->assertFailed();
    }
}
