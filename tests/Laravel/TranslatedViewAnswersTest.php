<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DetectDocumentLanguageJob;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DocumentLanguages;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DocumentLanguageSource;
use Shirahcan\AiClient\Laravel\DocumentLanguages\TranslatedViewAnswers;
use Shirahcan\AiClient\Laravel\DocumentLanguages\TranslatedViewReader;
use Shirahcan\AiClient\Laravel\DocumentLanguages\TranslatedViewRoutes;
use Shirahcan\AiClient\Laravel\DocumentLanguages\TranslationReported;

/** The product's side: who may open the document. Here `?staff=1` may also change its words. */
class ReadsOneDocument
{
    public function translation(Request $request, string $document, TranslatedViewAnswers $answers): mixed
    {
        return $document === 'secret' ? response()->json(['success' => false, 'message' => 'Not yours.'], 403)
            : $answers->to($request, new TranslatedViewReader('doc:'.$document, 'ann', ['fr-CA'], $request->boolean('staff')));
    }
}

/**
 * The shared answers behind the translated view (1.117.0).
 *
 * ⚠ WHAT THIS GUARDS: the product's own refusal comes first; the reader's language leads; a file is served inline under a
 * name that says it is a working copy; only those the product names may change the words; a report reaches the product; a
 * silent service is said in words.
 */
class TranslatedViewAnswersTest extends TestCase
{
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
        $this->service();   // nothing here may ask ai-service unless the test says what it answers
        Route::middleware('api')->group(fn () => TranslatedViewRoutes::mount('docs/{document}/translation', [ReadsOneDocument::class, 'translation']));
    }

    private function service(Response ...$answers): void
    {
        $this->app->instance(AiClient::class, new AiClient('http://127.0.0.1:8007', 'k', 60,
            new Guzzle(['handler' => HandlerStack::create(new MockHandler($answers)), 'base_uri' => 'http://127.0.0.1:8007/'])));
    }

    private static function says(array $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
    }

    public function test_the_products_refusal_comes_first_on_every_step(): void
    {
        foreach (TranslatedViewAnswers::STEPS as [$method, $under]) {
            $this->json($method, 'docs/secret/translation'.$under, ['language' => 'en'])->assertForbidden()->assertJsonPath('message', 'Not yours.');
        }
    }

    public function test_an_unread_document_is_checked_when_asked_and_only_then(): void
    {
        Queue::fake();
        $this->getJson('docs/d1/translation')->assertOk()->assertJsonPath('data.offer', 'check');
        Queue::assertNothingPushed();
        $this->postJson('docs/d1/translation')->assertStatus(202)->assertJsonPath('data.offer', 'checking');
        Queue::assertPushed(DetectDocumentLanguageJob::class, 1);
    }

    public function test_a_reader_views_it_in_their_language(): void
    {
        app(DocumentLanguages::class)->remember('doc:d1', 'es', 0.9);
        $ready = ['id' => 't1', 'status' => 'ready', 'target_language' => 'fr'];
        $this->service(self::says($ready, 202), self::says($ready), new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-fr'));

        $this->getJson('docs/d1/translation')->assertOk()->assertJsonPath('data.offer', 'view')->assertJsonPath('data.language', 'es')->assertJsonPath('data.target', 'fr');
        $this->postJson('docs/d1/translation', ['language' => 'fr'])->assertStatus(202)->assertJsonPath('data.translation.status', 'ready');
        $file = $this->get('docs/d1/translation/file?language=fr')->assertOk();
        $this->assertSame('%PDF-fr', $file->getContent());
        $this->assertSame('inline; filename="working-translation.pdf"', $file->headers->get('Content-Disposition'));
        $this->getJson('docs/d1/translation/file?language=es')->assertStatus(409);
        $this->postJson('docs/d1/translation', ['language' => 'klingon'])->assertStatus(422);
    }

    public function test_anyone_may_set_the_language_right_and_report_but_only_some_may_change_the_words(): void
    {
        Event::fake([TranslationReported::class]);
        app(DocumentLanguages::class)->remember('doc:d1', 'es', 0.9);

        $this->putJson('docs/d1/translation/language', ['language' => 'pt'])->assertOk()->assertJsonPath('data.language', 'pt')->assertJsonPath('data.language_corrected', true);
        $this->postJson('docs/d1/translation/report', ['language' => 'en', 'note' => 'The date is wrong.'])->assertCreated();
        Event::assertDispatched(TranslationReported::class, fn ($e) => $e->ref === 'doc:d1' && $e->note === 'The date is wrong.' && $e->by === 'ann');
        $this->getJson('docs/d1/translation/passages?language=en')->assertForbidden();
        $this->putJson('docs/d1/translation/passages', ['language' => 'en', 'original' => 'a', 'text' => 'b'])->assertForbidden();
        $this->getJson('docs/d1/translation/passages?language=en&staff=1')->assertStatus(409);
    }

    public function test_a_silent_service_is_said_in_words(): void
    {
        app(DocumentLanguages::class)->remember('doc:d1', 'es', 0.9);
        $this->service(...array_fill(0, 6, self::says(['message' => 'SQLSTATE something'], 500)));

        $this->postJson('docs/d1/translation', ['language' => 'en'])->assertStatus(503)->assertJsonPath('message', 'The translation service did not answer. Try again in a moment.');
    }
}
