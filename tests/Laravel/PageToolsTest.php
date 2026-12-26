<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DocumentLanguageSource;
use Shirahcan\AiClient\Laravel\DocumentQuality\CheckDocumentQualityJob;
use Shirahcan\AiClient\Laravel\DocumentQuality\DocumentQualities;
use Shirahcan\AiClient\Laravel\PageTools\PageToolRoutes;
use Shirahcan\AiClient\Laravel\PageTools\PageToolRuns;

/** 1.116.0: page tools, whether an upload can be read, and the seal. */
class PageToolsTest extends TestCase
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
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function defineRoutes($router): void
    {
        PageToolRoutes::mount();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        $this->app->instance(DocumentLanguageSource::class, new class implements DocumentLanguageSource
        {
            public function bytes(string $ref): ?array
            {
                return ['photo' => ['bytes' => "\xFF\xD8\xFF.", 'name' => 'a.jpg'], 'word' => ['bytes' => "PK\x03\x04", 'name' => 'a.docx']][$ref] ?? null;
            }

            public function refs(): iterable
            {
                return [];
            }
        });
    }

    protected function tearDown(): void
    {
        AiClient::pauseWhen(null);
        parent::tearDown();
    }

    /** @param  array{0: int, 1: array|string}  ...$answers */
    private function answers(array ...$answers): AiClient
    {
        $stack = HandlerStack::create(new MockHandler(array_map(fn ($a) => is_string($a[1])
            ? new Response($a[0], ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="Passport.pdf"'], $a[1])
            : new Response($a[0], ['Content-Type' => 'application/json'], (string) json_encode($a[1])), $answers)));
        $stack->push(Middleware::history($this->sent));
        $client = new AiClient('http://127.0.0.1:8007', 'k', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/']));
        $this->app->instance(AiClient::class, $client);

        return $client;
    }

    private static function person(int $id): User
    {
        return (new User)->forceFill(['id' => $id]);
    }

    private function body(int $n): string
    {
        return (string) $this->sent[$n]['request']->getBody();
    }

    public function test_a_person_puts_pages_together_and_nobody_else_opens_them(): void
    {
        $this->answers([202, ['id' => 'p1', 'status' => 'queued']], [200, ['id' => 'p1', 'status' => 'ready', 'metadata' => ['outputs' => [['name' => 'Passport', 'pages' => 2]]]]], [200, '%PDF-made']);
        $files = [UploadedFile::fake()->createWithContent('a.pdf', '%PDF-a'), UploadedFile::fake()->createWithContent('b.pdf', '%PDF-b')];
        $this->actingAs(self::person(7))->post('/ai/page-tools/pages', ['files' => $files, 'outputs' => '[{"name":"Passport","pages":[{"file":1,"page":1}]}]', 'max_bytes' => 4000000], ['Accept' => 'application/json'])
            ->assertStatus(202)->assertJsonPath('data.id', 'p1');
        $this->assertSame(2, substr_count($this->body(0), 'name="files[]"'));
        $this->assertStringContainsString('4000000', $this->body(0));

        $this->actingAs(self::person(8))->getJson('/ai/page-tools/pages/p1')->assertNotFound();
        $this->actingAs(self::person(8))->getJson('/ai/page-tools/pages/p1/file')->assertNotFound();
        $this->assertFalse(PageToolRuns::isFor('p1', null));

        $this->actingAs(self::person(7))->getJson('/ai/page-tools/pages/p1')->assertOk()->assertJsonPath('data.metadata.outputs.0.name', 'Passport');
        $file = $this->actingAs(self::person(7))->get('/ai/page-tools/pages/p1/file?output=1')->assertOk();
        $this->assertSame('%PDF-made', $file->getContent());
        $this->assertStringContainsString('Passport.pdf', (string) $file->headers->get('Content-Disposition'));
        $this->assertSame('output=1', $this->sent[2]['request']->getUri()->getQuery());
    }

    public function test_a_refusal_is_in_its_own_words_and_an_outage_is_not_blamed_on_the_file(): void
    {
        $this->answers([422, ['error' => 'too_large', 'message' => 'These files are more than 40 MB together.']], [500, ['message' => 'SQLSTATE']]);
        $photo = fn () => $this->actingAs(self::person(7))->post('/ai/page-tools/photo', ['file' => UploadedFile::fake()->createWithContent('a.jpg', 'x')], ['Accept' => 'application/json']);
        $photo()->assertStatus(422)->assertJsonPath('message', 'These files are more than 40 MB together.');
        $this->assertStringNotContainsString('SQLSTATE', (string) $photo()->assertStatus(503)->json('message'));
        $this->actingAs(self::person(7))->postJson('/ai/page-tools/pages', ['outputs' => '[]'])->assertStatus(422)->assertJsonPath('message', 'Bring at least one file.');
    }

    public function test_a_tidied_photo_comes_back_and_a_paused_product_asks_no_model(): void
    {
        $documents = $this->answers([202, ['id' => 't1', 'status' => 'queued']], [202, ['id' => 't2', 'status' => 'queued']])->documents();
        $documents->tidyPhoto('x', 'a.jpg');
        AiClient::pauseWhen(fn () => 'a test walk');
        $documents->quality('x', 'a.jpg');
        $this->assertStringContainsString("\r\nauto\r\n", $this->body(0));
        $this->assertStringContainsString("\r\nnever\r\n", $this->body(1));
    }

    private function check(string $ref, int $poll = 0): void
    {
        $this->app->call([new CheckDocumentQualityJob($ref, $poll), 'handle']);
    }

    public function test_an_upload_is_checked_and_only_what_is_worth_saying_is_said(): void
    {
        Queue::fake();
        $store = app(DocumentQualities::class);
        $this->answers([202, ['id' => 'q1', 'status' => 'queued']], [200, ['id' => 'q1', 'status' => 'ready', 'metadata' => ['verdict' => 'poor', 'problems' => ['blurry'],
            'pages' => [['page' => 1, 'problems' => []], ['page' => 2, 'problems' => ['blurry']]]]]]);
        $this->check('photo');
        $this->assertSame('checking', $store->notes(['photo'])['photo']['status']);
        Queue::assertPushed(CheckDocumentQualityJob::class, fn ($job) => $job->poll === 1);
        $this->check('photo', 1);
        $this->assertSame(['photo' => ['status' => 'ready', 'verdict' => 'poor', 'problems' => ['blurry'], 'pages' => [['page' => 2, 'problems' => ['blurry']]]]], $store->notes(['photo', 'never-checked']));

        $store->remember('photo', ['verdict' => 'good']);
        $this->assertSame([], $store->notes(['photo']));
        $store->checking('photo');
        $this->travel(11)->minutes();
        $this->assertSame([], $store->notes(['photo']), 'a check that died is not shown for ever');
        $store->forget('photo');
        $this->check('photo', 2);
        $this->assertNull($store->state('photo'), 'deleted while it was checked');
    }

    public function test_a_word_file_is_not_checked_and_an_outage_says_nothing_to_anybody(): void
    {
        Queue::fake();
        $this->answers([500, []]);
        $store = app(DocumentQualities::class);
        foreach (['word', 'gone'] as $ref) {
            $store->ask($ref);
            $this->assertSame('checking', $store->notes([$ref])[$ref]['status'], 'said at once, before a worker has it');
            $this->check($ref);
            $this->assertNull($store->state($ref));
        }
        Queue::assertPushed(CheckDocumentQualityJob::class, 2);
        Queue::fake();
        $this->check('photo');
        $this->assertSame('failed', app(DocumentQualities::class)->state('photo')['status']);
        $this->assertSame([], app(DocumentQualities::class)->notes(['photo']));
        Queue::assertNothingPushed();
    }

    public function test_a_file_is_sealed_or_there_is_no_certificate(): void
    {
        $documents = $this->answers([200, ['pdf' => base64_encode('%PDF-sealed'), 'sha256' => hash('sha256', '%PDF-sealed')]], [409, ['error' => 'no_certificate', 'message' => 'None.']],
            [200, ['sealed' => true, 'unchanged' => false, 'ours' => true, 'by' => 'Us', 'at' => null]])->documents();
        $this->assertSame('%PDF-sealed', $documents->seal('%PDF-', 'finished')->pdf);
        $this->assertNull($documents->seal('%PDF-'));
        $this->assertSame(['sealed' => true, 'unchanged' => false, 'ours' => true, 'by' => 'Us', 'at' => null], $documents->checkSeal('%PDF-'));
    }
}
