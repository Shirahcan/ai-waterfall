<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DocumentLanguages;
use Shirahcan\AiClient\Laravel\DocumentLanguages\StoredLanguage;

/**
 * The shared per-document language store (1.100.0, document-tools 07a1).
 *
 * ⚠ WHAT THIS GUARDS: one spelling for every product; a read's language is kept as ready; no row is "not checked"
 * (never English); a replaced document forgets its answer; the backfill's to-do list skips ready and pending refs and
 * gives up on a file after its attempts; and the table exists only when the product publishes it.
 */
class DocumentLanguagesStoreTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [AiClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
    }

    public function test_the_table_is_not_created_unless_the_product_publishes_it(): void
    {
        $this->artisan('migrate')->run();

        $this->assertFalse(Schema::hasTable(DocumentLanguages::TABLE));
    }

    public function test_codes_have_one_spelling(): void
    {
        $this->assertSame('fr', DocumentLanguages::normalise('fr-CA'));
        $this->assertSame('fr', DocumentLanguages::normalise(' FR '));
        $this->assertSame('pt', DocumentLanguages::normalise('pt_BR'));
        $this->assertSame('fil', DocumentLanguages::normalise('fil'));
        $this->assertNull(DocumentLanguages::normalise('French'));
        $this->assertNull(DocumentLanguages::normalise(''));
        $this->assertNull(DocumentLanguages::normalise(null));
    }

    public function test_a_read_language_is_kept_ready_and_offers_a_translation_only_to_another_reader(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        $store = new DocumentLanguages;

        $this->assertNull($store->for('doc-1'), 'no row is not checked, never English');

        $store->remember('doc-1', 'FR-ca', 0.93);
        $kept = $store->for('doc-1');

        $this->assertSame([StoredLanguage::READY, 'fr', StoredLanguage::SOURCE_READ], [$kept->status, $kept->language, $kept->source]);
        $this->assertEqualsWithDelta(0.93, $kept->confidence, 0.0001);
        $this->assertNotNull($kept->checkedAt);
        $this->assertTrue($kept->differsFrom('en'));
        $this->assertFalse($kept->differsFrom('fr-CA'));
    }

    public function test_an_unknown_language_is_ready_but_offers_nothing(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        $store = new DocumentLanguages;

        $store->remember('blank', null, 0.0, 'blank');

        $this->assertTrue($store->for('blank')->isReady());
        $this->assertFalse($store->for('blank')->differsFrom('en'));
    }

    public function test_one_row_per_ref_and_a_replaced_document_forgets(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        $store = new DocumentLanguages;

        $store->pending('doc-1', 'chk-1');
        $store->remember('doc-1', 'ar', 0.8, 'scan');

        $this->assertSame(1, \DB::table(DocumentLanguages::TABLE)->where('document_ref', 'doc-1')->count());
        $this->assertNull(\DB::table(DocumentLanguages::TABLE)->value('check_id'), 'a ready row drops its poll id');

        $store->forget('doc-1');
        $this->assertNull($store->for('doc-1'));
    }

    public function test_the_to_do_list_skips_ready_and_pending_and_gives_up_after_its_attempts(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        $store = new DocumentLanguages;

        $store->remember('ready', 'en', 1.0, 'text');
        $store->pending('pending', 'chk');
        $store->failed('once', 'documents-service said 404');
        foreach (range(1, 3) as $i) {
            $store->failed('thrice', 'unreadable');
        }

        $this->assertSame(['once', 'new'], $store->unchecked(['ready', 'pending', 'once', 'thrice', 'new']));
        $this->assertSame(3, $store->for('thrice')->attempts);
        $this->assertSame('unreadable', $store->for('thrice')->error);
        $this->assertSame([], $store->unchecked([]));
    }
}
