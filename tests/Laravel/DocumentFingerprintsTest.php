<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\DocumentFingerprints\DocumentFingerprints;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DocumentLanguageSource;

/**
 * The same file sent twice (1.114.0). ⚠ What this guards: only the refs a product names are ever compared, a document is
 * never its own twin, an unread one matches nothing, and the backfill reads each document once.
 */
class DocumentFingerprintsTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [AiClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    }

    private function store(): DocumentFingerprints
    {
        return app(DocumentFingerprints::class);
    }

    public function test_it_names_the_twins_among_the_documents_it_is_given(): void
    {
        foreach (['a' => 'bank', 'b' => 'passport', 'c' => 'bank', 'd' => 'bank'] as $ref => $bytes) {
            $this->store()->remember($ref, $bytes);
        }

        $this->assertSame(['a' => ['d', 'c']], $this->store()->same(['a', 'b'], ['d', 'a', 'b', 'c']));
    }

    public function test_a_twin_the_reader_may_not_open_is_never_named(): void
    {
        $this->store()->remember('mine', 'bank');
        $this->store()->remember('theirs', 'bank');

        $this->assertSame([], $this->store()->same(['mine'], ['mine']));
    }

    public function test_a_document_not_read_yet_matches_nothing(): void
    {
        $this->store()->remember('empty', '');
        $this->store()->failed('broken');
        $this->store()->failed('broken too');

        $this->assertSame([], $this->store()->same(['empty', 'broken', 'unknown'], ['empty', 'broken', 'broken too', 'unknown']));
    }

    public function test_a_replaced_file_loses_its_old_twin_and_a_copy_keeps_the_originals(): void
    {
        $store = $this->store();
        $store->remember('a', 'bank');
        $store->copy('a', 'copy');
        $store->copy('unread', 'copy of nothing');
        $this->assertSame(['a' => ['copy']], $store->same(['a'], ['a', 'copy', 'copy of nothing']));

        $store->remember('a', 'another file');
        $this->assertSame([], $store->same(['a'], ['a', 'copy']));

        $store->forget('copy');
        $this->assertSame(['copy'], $store->unread(['a', 'copy']));
    }

    public function test_a_file_on_disk_gives_the_same_answer_as_its_bytes(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'fp_');
        file_put_contents($path, 'bank');
        $this->assertTrue($this->store()->rememberFile('file', $path));
        $this->store()->remember('bytes', 'bank');
        unlink($path);

        $this->assertSame(['file' => ['bytes']], $this->store()->same(['file'], ['bytes']));
        $this->assertFalse($this->store()->rememberFile('gone', $path));
    }

    public function test_a_long_list_is_compared_whole(): void
    {
        $refs = array_map(fn (int $n) => "doc-{$n}", range(1, 1200));
        DB::table(DocumentFingerprints::TABLE)->insert(['document_ref' => 'doc-1', 'content_hash' => str_repeat('a', 64)]);
        DB::table(DocumentFingerprints::TABLE)->insert(['document_ref' => 'doc-1200', 'content_hash' => str_repeat('a', 64)]);

        $this->assertSame(['doc-1200'], $this->store()->same(['doc-1'], $refs)['doc-1']);
    }

    public function test_the_backfill_reads_each_document_once_and_gives_up_on_a_broken_one(): void
    {
        $source = new class implements DocumentLanguageSource
        {
            /** @var list<string> */
            public array $asked = [];

            public function bytes(string $ref): ?array
            {
                $this->asked[] = $ref;

                return match ($ref) {
                    'gone' => null,
                    'refused' => throw new \RuntimeException('no'),
                    default => ['bytes' => 'bank', 'name' => 'a.pdf'],
                };
            }

            public function refs(): iterable
            {
                yield from ['a', 'gone', 'refused', 'b'];
            }
        };
        $this->app->instance(DocumentLanguageSource::class, $source);

        $this->artisan('ai:documents-fingerprint --dry-run')->expectsOutputToContain('Would read 4 of 4')->assertSuccessful();
        $this->assertSame([], $source->asked);

        $this->artisan('ai:documents-fingerprint --chunk=1 --attempts=2')
            ->expectsOutputToContain('Fingerprinted 2 of 4 document(s); 2 could not be read.')->assertSuccessful();
        $this->assertSame(['a' => ['b']], $this->store()->same(['a'], ['a', 'b']));

        $source->asked = [];
        $this->artisan('ai:documents-fingerprint --attempts=2')->assertSuccessful();
        $this->artisan('ai:documents-fingerprint --attempts=2')->assertSuccessful();
        $this->assertSame(['gone', 'refused'], $source->asked);
    }

    public function test_the_backfill_stops_at_its_limit_and_refuses_without_a_source(): void
    {
        $this->artisan('ai:documents-fingerprint')->assertFailed();

        $this->app->instance(DocumentLanguageSource::class, new class implements DocumentLanguageSource
        {
            public function bytes(string $ref): ?array
            {
                return ['bytes' => $ref, 'name' => 'a.pdf'];
            }

            public function refs(): iterable
            {
                yield from ['a', 'b', 'c'];
            }
        });
        $this->artisan('ai:documents-fingerprint --limit=2 --chunk=2')->assertSuccessful();

        $this->assertSame(2, DB::table(DocumentFingerprints::TABLE)->count());
    }
}
