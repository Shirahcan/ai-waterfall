<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Chat\ChatTurnResult;
use Shirahcan\AiClient\Laravel\DocumentJobs\DocumentJobRoutes;
use Shirahcan\AiClient\Laravel\DocumentJobs\DocumentJobs;

/**
 * Document jobs started in a chat (1.117.0).
 *
 * ⚠ WHAT THIS GUARDS: only the person whose chat started a job polls it or gets its file; a job never changes hands; a
 * failed job says why; the service being down is said in words, never as its own error.
 */
class DocumentJobsTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [AiClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        Route::middleware('api')->group(fn () => DocumentJobRoutes::mount('jobs'));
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

    private function person(string $id): User
    {
        $user = new User;
        $user->setKeyType('string');
        $user->setIncrementing(false);
        $user->id = $id;

        return $user;
    }

    public function test_a_file_result_card_is_read_from_the_answer(): void
    {
        $card = ['job' => 'translate', 'id' => 'j1', 'status' => 'queued', 'filename' => 'acte.pdf', 'message' => 'On it.', 'extra' => 'x', 'kind' => 'no'];
        $result = new ChatTurnResult('Working on it.', [['type' => 'file_result', 'payload' => $card]]);

        $this->assertSame(['job' => 'translate', 'id' => 'j1', 'status' => 'queued', 'filename' => 'acte.pdf', 'message' => 'On it.'], $result->fileResult());
        $this->assertNull((new ChatTurnResult('Hello.'))->fileResult());
    }

    public function test_only_the_person_whose_chat_started_a_job_reaches_it(): void
    {
        $this->service(
            self::says(['id' => 'j1', 'status' => 'ready', 'target_language' => 'en']),
            new Response(200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="acte.pdf"'], '%PDF-1'),
        );
        $jobs = app(DocumentJobs::class);
        $card = ['job' => 'translate', 'id' => 'j1', 'filename' => 'relevé.pdf'];
        $jobs->remember('ann', $card, 'c1');
        $jobs->remember('bob', $card, 'c2');   // the same job named again never changes hands

        $this->actingAs($this->person('bob'))->getJson('jobs/translate/j1')->assertNotFound();
        $this->actingAs($this->person('bob'))->get('jobs/translate/j1/file')->assertNotFound();
        $this->actingAs($this->person('ann'))->getJson('jobs/translate/j1')->assertOk()
            ->assertJsonPath('data.status', 'ready')->assertJsonPath('data.note', 'This is a working translation, not a certified one.');
        $file = $this->actingAs($this->person('ann'))->get('jobs/translate/j1/file')->assertOk();
        $this->assertSame('%PDF-1', $file->getContent());
        $this->assertStringContainsString('attachment', (string) $file->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $file->headers->get('Cache-Control'));
        $this->actingAs($this->person('ann'))->getJson('jobs/anonymize/j1')->assertNotFound();
        $this->actingAs($this->person('ann'))->getJson('jobs/anything/j1')->assertNotFound();
    }

    public function test_nothing_that_is_not_a_job_is_kept(): void
    {
        $this->service();
        $jobs = app(DocumentJobs::class);
        $jobs->remember('ann', ['job' => 'shell', 'id' => 'j1']);
        $jobs->remember('ann', ['job' => 'edit']);
        $jobs->remember('', ['job' => 'edit', 'id' => 'j1']);

        $this->assertDatabaseCount(DocumentJobs::TABLE, 0);
    }

    public function test_a_failed_job_says_why_and_a_silent_service_says_try_again(): void
    {
        $this->service(self::says(['id' => 'j2', 'status' => 'failed', 'error' => 'That file is locked with a password.']), self::says(['message' => 'boom'], 500), self::says(['message' => 'boom'], 500), self::says(['message' => 'boom'], 500));
        app(DocumentJobs::class)->remember('ann', ['job' => 'anonymize', 'id' => 'j2']);

        $this->actingAs($this->person('ann'))->getJson('jobs/anonymize/j2')->assertOk()->assertJsonPath('data.error', 'That file is locked with a password.');
        $this->actingAs($this->person('ann'))->getJson('jobs/anonymize/j2')->assertStatus(503)->assertJsonPath('message', 'I could not check on that file just now. Try again in a moment.');
    }
}
