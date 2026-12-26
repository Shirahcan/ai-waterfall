<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\DocumentComparison;
use Shirahcan\AiClient\Laravel\Documents\CompareRoutes;
use Shirahcan\AiClient\Laravel\Documents\Comparisons;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** 1.119.0: two versions of a document compared, for the one person who asked. */
class ComparisonsTest extends TestCase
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
        CompareRoutes::mount();
    }

    protected function tearDown(): void
    {
        AiClient::pauseWhen(null);
        Comparisons::allowWhile(null);
        parent::tearDown();
    }

    private function comparisons(Response|array ...$answers): Comparisons
    {
        $stack = HandlerStack::create(new MockHandler(array_map(fn ($a) => $a instanceof Response ? $a
            : new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($a)), $answers)));
        $stack->push(Middleware::history($this->sent));
        $client = new AiClient('http://127.0.0.1:8007', 'test-key', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/']));
        $this->app->instance(AiClient::class, $client);

        return new Comparisons($client);
    }

    private function person(int $id, ?User $as = null): User
    {
        return ($as ?? new User)->forceFill(['id' => $id]);
    }

    private const FILES = [['bytes' => 'one', 'name' => 'Agreement sent.docx'], ['bytes' => 'two', 'name' => 'Agreement signed.pdf']];

    public function test_two_files_a_person_brings_need_only_the_mounted_routes(): void
    {
        $found = ['same' => false, 'summary' => 'The fee goes up.', 'changes' => [['id' => 'c1', 'kind' => 'changed', 'says' => null]], 'unread' => ['before' => [], 'after' => [2]]];
        $this->comparisons(
            ['id' => 'run-1', 'status' => 'queued', 'metadata' => null],
            ['id' => 'run-1', 'status' => 'working', 'metadata' => ['steps' => 5, 'steps_done' => 2]],
            ['id' => 'run-1', 'status' => 'ready', 'metadata' => ['steps' => 5, 'steps_done' => 5], 'comparison' => $found],
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-after'),
        );
        $this->actingAs($this->person(7));
        $files = ['before' => UploadedFile::fake()->createWithContent('Agreement sent.docx', 'one'), 'after' => UploadedFile::fake()->createWithContent('Agreement signed.pdf', 'two')];
        $started = $this->post('ai/compare', $files + ['language' => 'French'], ['Accept' => 'application/json'])->assertStatus(202)
            ->assertJsonPath('data.status', 'queued')->assertJsonPath('data.comparison', null);
        $id = $started->json('data.id');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $id, 'it goes in an address as it is');
        $this->assertStringNotContainsString('run-1', $id);

        $this->getJson("ai/compare/{$id}")->assertOk()->assertJsonPath('data.step', 2)->assertJsonPath('data.steps', 5)
            ->assertJsonPath('data.names', ['before' => 'Agreement sent.docx', 'after' => 'Agreement signed.pdf']);
        $this->assertSame($found, $this->getJson("ai/compare/{$id}")->json('data.comparison'));
        $file = $this->get("ai/compare/{$id}/file?side=after")->assertOk();
        $this->assertSame(['%PDF-after', 'application/pdf'], [$file->getContent(), $file->headers->get('Content-Type')]);

        $this->assertMatchesRegularExpression('/name="before"; filename="Agreement sent.docx".*one.*name="after"; filename="Agreement signed.pdf".*two.*name="language".*French/s', (string) $this->sent[0]['request']->getBody());
        $this->assertSame('/api/v1/documents/compare/run-1/file?side=after', $this->sent[3]['request']->getUri()->getPath().'?'.$this->sent[3]['request']->getUri()->getQuery());
    }

    public function test_what_is_refused_is_said_in_words_and_a_service_that_is_away_is_not_the_files_fault(): void
    {
        $this->comparisons(new Response(422, [], '{"message":"The later version is locked with a password."}'), new Response(500, [], 'boom /var/www'));
        $this->actingAs($this->person(7));
        $files = fn () => ['before' => UploadedFile::fake()->createWithContent('a.pdf', 'one'), 'after' => UploadedFile::fake()->createWithContent('b.pdf', 'two')];
        $ask = fn (array $with) => $this->post('ai/compare', $with, ['Accept' => 'application/json']);
        $ask(['before' => $files()['before']])->assertStatus(422)->assertJsonPath('errors.after.0', 'Choose the later version.');
        $ask($files())->assertStatus(422)->assertJsonPath('message', 'The later version is locked with a password.');
        $away = $ask($files());
        $this->assertContains($away->status(), [422, 503]);
        $this->assertStringNotContainsString('/var/www', $away->getContent());
    }

    public function test_nobody_else_can_use_the_id_and_nothing_is_asked_of_the_service_for_them(): void
    {
        $comparisons = $this->comparisons(['id' => 'run-1', 'status' => 'queued']);
        $me = $this->person(7);
        $another = $this->person(8);
        $sameNumber = $this->person(7, new class extends User {});
        $id = $comparisons->start($me, ...self::FILES)['id'];
        foreach ([fn () => $comparisons->state($another, $id), fn () => $comparisons->file($another, $id, 'before'), fn () => $comparisons->state($sameNumber, $id),
            fn () => $comparisons->state($me, 'run-1'), fn () => $comparisons->state($me, substr($id, 0, -4).'AAAA'), fn () => $comparisons->file($me, $id, 'other')] as $n => $try) {
            try {
                $try();
                $this->fail("try {$n} was answered");
            } catch (NotFoundHttpException) {
                $this->assertCount(1, $this->sent);
            }
        }
        $this->getJson("ai/compare/{$id}")->assertUnauthorized();
        $this->actingAs($another)->getJson("ai/compare/{$id}")->assertNotFound();
        $this->assertCount(1, $this->sent);
    }

    public function test_somebody_taken_off_the_case_can_no_longer_look(): void
    {
        $state = ['id' => 'run-1', 'status' => 'working'];
        $comparisons = $this->comparisons($state, $state, $state, $state);
        $asked = [];
        Comparisons::allowWhile(function ($reader, array $about) use (&$asked) {
            $asked[] = [$reader->getAuthIdentifier(), $about];

            return count($asked) === 1;
        });
        $me = $this->person(7);
        $own = $comparisons->start($me, ...self::FILES);
        $id = $comparisons->start($me, ...self::FILES, about: ['case' => 12])['id'];
        $this->assertSame('working', $comparisons->state($me, $own['id'])['status'], 'their own two files: nobody is asked');
        $this->assertSame('working', $comparisons->state($me, $id)['status']);
        try {
            $comparisons->state($me, $id);
            $this->fail('still answered');
        } catch (NotFoundHttpException) {
            $this->assertSame([[7, ['case' => 12]], [7, ['case' => 12]]], $asked);
        }
    }

    public function test_with_paid_ai_paused_it_is_compared_without_any(): void
    {
        $comparisons = $this->comparisons(['id' => 'a', 'status' => 'queued'], ['id' => 'b', 'status' => 'queued']);
        AiClient::pauseWhen(fn () => 'a test session');
        $comparisons->start($this->person(7), ...self::FILES);
        AiClient::pauseWhen(null);
        $comparisons->start($this->person(7), ...self::FILES);
        $ai = array_map(fn ($s) => preg_match('/name="ai".*?\r\n\r\n(\d)/s', (string) $s['request']->getBody(), $m) ? $m[1] : null, $this->sent);
        $this->assertSame(['0', '1'], $ai);
    }

    public function test_one_the_service_has_deleted_says_so(): void
    {
        $comparisons = $this->comparisons(['id' => 'run-1', 'status' => 'queued'], new Response(404, [], '{"message":"No such document request for this product."}'));
        $id = $comparisons->start($this->person(7), ...self::FILES)['id'];
        $this->actingAs($this->person(7))->getJson("ai/compare/{$id}")->assertNotFound()
            ->assertJsonPath('message', 'This comparison is no longer kept. Compare the two files again.');
    }

    public function test_nothing_changed_is_only_said_when_the_service_says_so(): void
    {
        $read = fn (array $answer) => DocumentComparison::fromAnswer($answer);
        $this->assertTrue($read(['status' => 'ready', 'comparison' => ['same' => true]])->nothingChanged());
        $this->assertFalse($read(['status' => 'ready', 'comparison' => ['same' => false, 'changes' => [], 'unread' => ['after' => [3]]]])->nothingChanged());
        $this->assertFalse($read(['status' => 'working'])->nothingChanged());
        $this->assertSame(['before' => [], 'after' => [3]], $read(['status' => 'ready', 'comparison' => ['unread' => ['after' => [3]]]])->unread());
    }
}
