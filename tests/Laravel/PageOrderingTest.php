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
use Shirahcan\AiClient\Laravel\PageTools\PageOrderingRoutes;

/** 1.129.0: loose pages put in reading order. */
class PageOrderingTest extends TestCase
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
        PageOrderingRoutes::mount();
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

    private function send()
    {
        return $this->actingAs(self::person(7))->post('/ai/order-pages', [
            'files' => [UploadedFile::fake()->createWithContent('one.jpg', 'photo one'), UploadedFile::fake()->createWithContent('two.pdf', '%PDF-two')],
            'pages' => '[{"file":1,"page":1,"rotate":0},{"file":0,"page":1,"rotate":90}]',
        ], ['Accept' => 'application/json']);
    }

    public function test_the_order_comes_back_only_to_the_person_who_asked(): void
    {
        $pages = [['page' => 2, 'turn' => 0, 'blank' => false, 'seen' => true], ['page' => 1, 'turn' => 90, 'blank' => false, 'seen' => true]];
        $this->answers([202, ['id' => 'o1', 'status' => 'queued']],
            [200, ['id' => 'o1', 'status' => 'working', 'metadata' => ['steps' => 3, 'steps_done' => 1]]],
            [200, ['id' => 'o1', 'status' => 'ready', 'metadata' => ['steps' => 3, 'steps_done' => 3], 'ordered' => ['sure' => 'high', 'pages' => $pages]]]);
        $this->send()->assertStatus(202)->assertJsonPath('data.id', 'o1')->assertJsonPath('data.pages', null);
        $body = (string) $this->sent[0]['request']->getBody();
        $this->assertSame(2, substr_count($body, 'name="files[]"'));
        $this->assertStringContainsString('{"file":0,"page":1,"rotate":90}', $body);

        $this->actingAs(self::person(8))->getJson('/ai/order-pages/o1')->assertNotFound();
        $this->assertCount(1, $this->sent, 'refused here, not asked');
        $this->actingAs(self::person(7))->getJson('/ai/order-pages/o1')->assertOk()->assertJsonPath('data.step', 1)->assertJsonPath('data.pages', null);
        $this->actingAs(self::person(7))->getJson('/ai/order-pages/o1')->assertOk()->assertJsonPath('data.sure', 'high')->assertJsonPath('data.pages', $pages);
    }

    public function test_a_refusal_keeps_its_words_and_a_pause_or_an_outage_leaves_the_pages_to_the_person(): void
    {
        Exceptions::fake();
        $this->answers([422, ['message' => 'Up to 60 pages can be put in order at a time.']], [500, ['message' => 'SQLSTATE']]);
        $this->send()->assertStatus(422)->assertJsonPath('message', 'Up to 60 pages can be put in order at a time.');
        $this->assertStringContainsString('move them yourself', (string) $this->send()->assertStatus(503)->json('message'));
        Exceptions::assertReportedCount(1);

        AiClient::pauseWhen(fn () => 'a demo');
        $this->send()->assertStatus(503);
        $this->assertCount(2, $this->sent, 'nothing is sent while paid AI is paused');
        Exceptions::assertReportedCount(1);
    }
}
