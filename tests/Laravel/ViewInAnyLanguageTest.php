<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DetectDocumentLanguageJob;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DocumentLanguages;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DocumentLanguageSource;
use Shirahcan\AiClient\Laravel\DocumentLanguages\Languages;
use Shirahcan\AiClient\Laravel\DocumentLanguages\TranslatedViews;
use Shirahcan\AiClient\Laravel\DocumentLanguages\TranslationReported;

/**
 * "View in ..." (1.107.0, plan view-in-any-language-2026-12-22).
 *
 * ⚠ WHAT THIS GUARDS: the reader's likely language is first and the document's own is never offered; what a reader last
 * chose leads next time; a person's word on the document's language stands over a later check; a correction travels with
 * the next request and the page made before it is not served after it; an undo returns to the first page; the words are
 * encrypted at rest; a report reaches the product's listener without the passages.
 */
class ViewInAnyLanguageTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    protected function getPackageProviders($app): array
    {
        return [AiClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        $this->app->bind(DocumentLanguageSource::class, fn () => new class implements DocumentLanguageSource
        {
            public function bytes(string $ref): ?array
            {
                return ['bytes' => '%PDF-'.$ref, 'name' => 'acte.pdf'];
            }

            public function refs(): iterable
            {
                return [];
            }
        });
    }

    private function views(array ...$answers): TranslatedViews
    {
        $stack = HandlerStack::create(new MockHandler(array_map(
            fn ($a) => new Response($a['http'] ?? 200, ['Content-Type' => 'application/json'], json_encode($a)), $answers)));
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(AiClient::class, new AiClient('http://127.0.0.1:8007', 'k', 60,
            new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/'])));

        return app(TranslatedViews::class);
    }

    private function codes(array $choices, int $n = 3): array
    {
        return array_slice(array_column($choices, 'code'), 0, $n);
    }

    public function test_the_likely_language_is_first_and_the_documents_own_is_never_offered(): void
    {
        $this->assertSame(['en', 'am', 'ar'], $this->codes(Languages::choices('fr', ['fr-CA'])), 'a French reader of a French page: English, then by name');
        $choices = Languages::choices('fr', ['es-MX', null, 'fr', 'nonsense!', 'pt']);
        $this->assertSame(['es', 'pt', 'en', 'am'], $this->codes($choices, 4));
        $this->assertNotContains('fr', array_column($choices, 'code'));
        $this->assertSame(['code' => 'es', 'name' => 'Spanish', 'own_name' => 'Español', 'likely' => true], $choices[0]);
        $this->assertSame(['fr', 'en', 'es'], Languages::fromHeader('es;q=0.4, fr-CA, en;q=0.8, fr;q=0.9, *;q=0.1, de;q=0'));

        config(['ai-client.document_languages.targets' => 'en, fr,xx']);
        $this->assertSame(['fr'], array_column(Languages::choices('en', ['es']), 'code'), 'a product may offer fewer');
    }

    public function test_the_state_follows_the_check_and_remembers_what_the_reader_last_chose(): void
    {
        $views = $this->views(['id' => 't1', 'status' => 'queued', 'target' => 'es'], ['id' => 't1', 'status' => 'ready', 'target' => 'es', 'source_language' => 'fr']);
        $this->assertSame(['check', null, null], array_values(array_intersect_key($views->state('d', 'u1'), ['offer' => 1, 'language' => 1, 'translation' => 1])));
        app(DocumentLanguages::class)->remember('d', 'fr');

        $state = $views->state('d', 'u1', ['en-CA']);
        $this->assertSame(['view', 'French', false, 'en', null], [$state['offer'], $state['language_name'], $state['language_corrected'], $state['target'], $state['translation']]);

        $views->choose('d', 'u1', 'es');
        $state = $views->state('d', 'u1', ['en-CA']);
        $this->assertSame(['es', 'ready'], [$state['target'], $state['translation']['status']]);
        $this->assertSame(['es', 'en'], $this->codes($state['languages'], 2));
        $this->assertSame('en', $views->state('d', 'somebody-else', ['en'])['target'], 'one reader\'s choice is not another\'s');
    }

    public function test_a_persons_word_on_the_language_stands_over_a_later_check(): void
    {
        $store = app(DocumentLanguages::class);
        $store->remember('d', 'es');
        $views = $this->views(['id' => 'l1', 'status' => 'ready', 'language' => 'es']);
        $this->assertFalse($views->correctLanguage('d', 'not a language', 'u1'));
        $this->assertTrue($views->correctLanguage('d', 'pt-BR', 'u1'));
        $store->remember('d', 'es');
        (new DetectDocumentLanguageJob('d'))->handle(app(AiClient::class), $store, app(DocumentLanguageSource::class));

        $kept = $store->for('d');
        $this->assertSame(['pt', 'es', 'u1', true], [$kept->language, $kept->detectedLanguage, $kept->correctedBy, $kept->isCorrected()]);
        $state = $views->state('d', 'u1', ['pt']);
        $this->assertTrue($state['language_corrected']);
        $this->assertNotContains('pt', array_column($state['languages'], 'code'));
        $views->correctLanguage('d', 'gl', 'u1');
        $this->assertSame('es', $store->for('d')->detectedLanguage, 'what was detected is kept through a second correction');
    }

    public function test_a_correction_is_a_new_page_and_an_undo_returns_to_the_first(): void
    {
        app(DocumentLanguages::class)->remember('d', 'fr');
        $views = $this->views(
            ['id' => 't1', 'status' => 'ready', 'target' => 'en'],
            ['id' => 't2', 'status' => 'queued', 'target' => 'en'],
            ['id' => 't1', 'status' => 'ready', 'target' => 'en'],
        );
        $views->start('d', 'en');
        $this->assertSame('t2', $views->correctPassage('d', 'en', 'Motif : fonds', 'Ground: funds', 'u1')->id, 'the page made before is not served');
        $body = (string) $this->sent[1]['request']->getBody();
        $this->assertStringContainsString('[{"original":"Motif : fonds","text":"Ground: funds"}]', $body);

        $row = DB::table('ai_document_translation_notes')->first();
        $this->assertStringNotContainsString('Ground', $row->text.$row->original);

        $this->assertSame('t1', $views->undoPassage('d', 'en', "Motif :\nfonds")->id);
        $this->assertSame(0, DB::table('ai_document_translation_notes')->count());
    }

    public function test_a_report_reaches_the_product_and_a_cleared_translation_is_offered_again(): void
    {
        Event::fake([TranslationReported::class]);
        app(DocumentLanguages::class)->remember('d', 'fr');
        $views = $this->views(['id' => 't1', 'status' => 'ready', 'target' => 'en'], ['http' => 404, 'message' => 'gone']);
        $views->start('d', 'en');
        $views->report('d', 'en', 'The date is wrong', 'u1');
        Event::assertDispatched(TranslationReported::class, fn ($e) => [$e->ref, $e->target, $e->documentLanguage, $e->note, $e->by] === ['d', 'en', 'fr', 'The date is wrong', 'u1']);

        $this->assertNull($views->state('d', 'u1')['translation'], 'cleared by ai-service: ready to be asked for again');
        $this->assertNull($views->passages('d', 'en'));
    }
}
