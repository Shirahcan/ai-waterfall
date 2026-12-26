<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\PageTools\PageToolRuns;
use Shirahcan\AiClient\Laravel\PageTools\ScanSorting;
use Shirahcan\AiClient\Laravel\PageTools\ScanSortingRoutes;

/** 1.124.0: a scan of several papers, sorted into its documents. */
class ScanSortingTest extends TestCase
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

    protected function defineRoutes($router): void
    {
        ScanSortingRoutes::mount();
    }

    protected function tearDown(): void
    {
        AiClient::pauseWhen(null);
        parent::tearDown();
    }

    /** @param  array{0: int, 1: array}  ...$answers */
    private function answers(array ...$answers): void
    {
        $stack = HandlerStack::create(new MockHandler(array_map(fn ($a) => new Response($a[0], ['Content-Type' => 'application/json'], (string) json_encode($a[1])), $answers)));
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(AiClient::class, new AiClient('http://127.0.0.1:8007', 'k', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/'])));
    }

    private static function person(int $id): User
    {
        return (new User)->forceFill(['id' => $id]);
    }

    private function send(string $bytes = '%PDF-scan')
    {
        return $this->actingAs(self::person(7))->post('/ai/sort-scan', ['file' => UploadedFile::fake()->createWithContent('scan.pdf', $bytes)], ['Accept' => 'application/json']);
    }

    public function test_a_scan_comes_back_as_documents_and_only_to_the_person_who_brought_it(): void
    {
        $documents = [['what' => 'Passport', 'whose' => 'Maria Garcia', 'match' => null, 'sure' => 'yes', 'pages' => [['page' => 1, 'turn' => 90, 'blank' => false, 'seen' => true]]]];
        $this->answers([202, ['id' => 's1', 'status' => 'queued']],
            [200, ['id' => 's1', 'status' => 'working', 'metadata' => ['steps' => 3, 'steps_done' => 1, 'total' => 9], 'sorted' => ['documents' => $documents]]],
            [200, ['id' => 's1', 'status' => 'ready', 'metadata' => ['steps' => 3, 'steps_done' => 3, 'total' => 9], 'sorted' => ['documents' => $documents]]]);
        $this->send()->assertStatus(202)->assertJsonPath('data.id', 's1')->assertJsonPath('data.documents', null);
        $this->assertStringContainsString('filename="scan.pdf"', (string) $this->sent[0]['request']->getBody());

        $this->actingAs(self::person(8))->getJson('/ai/sort-scan/s1')->assertNotFound();
        $this->assertCount(1, $this->sent, 'refused here, not asked');
        $this->actingAs(self::person(7))->getJson('/ai/sort-scan/s1')->assertOk()->assertJsonPath('data.step', 1)->assertJsonPath('data.pages', 9)->assertJsonPath('data.documents', null);
        $this->actingAs(self::person(7))->getJson('/ai/sort-scan/s1')->assertOk()->assertJsonPath('data.documents', $documents);
    }

    public function test_a_product_says_which_papers_it_waits_for_and_whose(): void
    {
        $this->answers([202, ['id' => 's2', 'status' => 'queued']]);
        $answer = ScanSorting::answer(fn () => app(ScanSorting::class)->start(self::person(7), '%PDF-', '', ['Passport of Maria', 'Work permit'], ['Maria Garcia'], [null, 'The permit '.str_repeat('é', 400)]), 202);
        $this->assertSame(202, $answer->getStatusCode());
        $body = (string) $this->sent[0]['request']->getBody();
        $this->assertSame(2, substr_count($body, 'name="expected[]"'));
        $this->assertStringContainsString('Passport of Maria', $body);
        $this->assertSame(1, substr_count($body, 'name="people[]"'));
        $this->assertSame(2, substr_count($body, 'name="expected_about[]"'), 'one for each paper, or they would shift onto the wrong one');
        $this->assertSame(300 - mb_strlen('The permit '), substr_count($body, 'é'));
        $this->assertTrue(PageToolRuns::isFor('s2', self::person(7)));
    }

    public function test_a_refusal_keeps_its_words_and_a_pause_or_an_outage_leaves_the_scan_to_the_person(): void
    {
        Exceptions::fake();
        $this->answers([422, ['error' => 'unsupported_file', 'message' => 'Only a PDF can be sorted into its documents.']], [500, ['message' => 'SQLSTATE']]);
        $this->send('word')->assertStatus(422)->assertJsonPath('message', 'Only a PDF can be sorted into its documents.');
        $this->assertStringContainsString('still split it yourself', (string) $this->send()->assertStatus(503)->json('message'));
        Exceptions::assertReportedCount(1);

        AiClient::pauseWhen(fn () => 'a demo');
        $this->send()->assertStatus(503);
        $this->assertCount(2, $this->sent, 'nothing is sent while paid AI is paused');
        Exceptions::assertReportedCount(1);
        $this->actingAs(self::person(7))->postJson('/ai/sort-scan')->assertStatus(422)->assertJsonPath('message', 'Bring a scan first.');
    }
}
