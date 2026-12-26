<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\DocumentRead;
use Shirahcan\AiClient\Laravel\DocumentFacts\DocumentFactAnswers;
use Shirahcan\AiClient\Laravel\DocumentFacts\DocumentFactReader;
use Shirahcan\AiClient\Laravel\DocumentFacts\DocumentFactRoutes;
use Shirahcan\AiClient\Laravel\DocumentFacts\DocumentFacts;

/** 1.118.0: what was read out of a document, and a person's word over it. */
class DocumentFactsTest extends TestCase
{
    public static bool $staff = true;

    /** @var list<array{string, mixed, string}> */
    public static array $told = [];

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
        [self::$staff, self::$told] = [true, []];
        DocumentFactRoutes::mount('papers/{paper}/facts', [PaperFactsController::class, 'facts']);
    }

    private function facts(): DocumentFacts
    {
        return $this->app->make(DocumentFacts::class);
    }

    private function passport(string $expiry = '2030-06-30', string $check = 'quoted'): DocumentRead
    {
        return DocumentRead::fromAnswer(['id' => 'r1', 'status' => 'ready', 'values' => [
            'document_kind' => ['value' => 'passport', 'page' => 1, 'words' => 'PASSPORT', 'sure' => 'high', 'check' => 'quoted'],
            'expiry_date' => ['value' => $expiry, 'page' => 1, 'words' => '30 JUN', 'sure' => 'high', 'check' => $check],
            'issue_date' => null]]);
    }

    public function test_it_keeps_what_was_read_encrypted_and_says_what_was_not_found(): void
    {
        $this->facts()->remember('p1', $this->passport(check: 'unconfirmed'));

        $this->assertStringNotContainsString('30 JUN', (string) json_encode(DB::table(DocumentFacts::TABLE)->get()));
        [$kind, $expiry, $issue] = $this->facts()->of('p1');
        $this->assertSame(['passport', 'text', false], [$kind['value'], $kind['kind'], $kind['to_check']]);
        $this->assertSame(['2030-06-30', 'date', true, 1, '30 JUN'], [$expiry['value'], $expiry['kind'], $expiry['to_check'], $expiry['read']['page'], $expiry['read']['words']]);
        $this->assertSame([null, null, false], [$issue['value'], $issue['read'], $issue['to_check']]);
        $this->assertSame(['p1' => 1], $this->facts()->toCheck(['p1', 'p2']));
        $this->assertSame([], $this->facts()->toCheck(['p1'], ['issue_date']));
    }

    public function test_a_persons_word_stays_over_a_later_read_and_a_failed_read_changes_nothing(): void
    {
        $this->facts()->remember('p1', $this->passport(check: 'unconfirmed'));
        $this->assertSame(DocumentFacts::CORRECTED, $this->facts()->decide('p1', 'expiry_date', '2031-01-01', 'u1'));
        $this->assertSame([], $this->facts()->toCheck(['p1']));

        $this->assertSame([true, false], [$this->facts()->isDecided('p1', 'expiry_date'), $this->facts()->isDecided('p1', 'issue_date')]);
        $this->assertSame(['p1'], $this->facts()->known(['p1', 'p2']));

        $this->facts()->remember('p1', $this->passport('2029-01-01', 'unconfirmed'));
        $this->facts()->remember('p1', DocumentRead::fromAnswer(['status' => 'failed']));
        $expiry = $this->facts()->of('p1')[1];
        $this->assertSame(['2031-01-01', '2029-01-01', false], [$expiry['value'], $expiry['read']['value'], $expiry['to_check']]);

        $this->facts()->forget('p1');
        $this->assertSame([], $this->facts()->of('p1'));
    }

    public function test_the_page_confirms_corrects_and_says_there_is_none(): void
    {
        $this->facts()->remember('p1', $this->passport(check: 'unconfirmed'));

        $this->putJson('papers/p1/facts', ['key' => 'expiry_date', 'value' => '2030-06-30'])->assertOk()
            ->assertJsonPath('data.may_decide', true)->assertJsonPath('data.facts.0.decision', 'confirmed')
            ->assertJsonMissingPath('data.facts.0.decided_by');
        $this->putJson('papers/p1/facts', ['key' => 'expiry_date', 'value' => '30 June'])->assertStatus(422);
        $this->putJson('papers/p1/facts', ['key' => 'expiry_date', 'value' => null])->assertOk()
            ->assertJsonPath('data.facts.0.decision', 'corrected')->assertJsonPath('data.facts.0.value', null);
        $this->putJson('papers/p1/facts', ['key' => 'issue_date', 'value' => '2020-07-01'])->assertOk()->assertJsonPath('data.facts.1.value', '2020-07-01');
        $this->assertSame([['expiry_date', '2030-06-30', 'confirmed'], ['expiry_date', null, 'corrected'], ['issue_date', '2020-07-01', 'corrected']], self::$told);

        // Only the facts the product shows this person, in its order.
        $this->getJson('papers/p1/facts')->assertOk()->assertJsonCount(2, 'data.facts');
        $this->putJson('papers/p1/facts', ['key' => 'document_kind', 'value' => 'visa'])->assertNotFound();
        $this->putJson('papers/none/facts', ['key' => 'expiry_date', 'value' => null])->assertNotFound();

        self::$staff = false;
        $this->putJson('papers/p1/facts', ['key' => 'expiry_date', 'value' => null])->assertForbidden();
        $this->getJson('papers/p1/facts')->assertOk()->assertJsonPath('data.may_decide', false);
    }
}

class PaperFactsController
{
    public function facts(Request $request, string $paper, DocumentFactAnswers $answers)
    {
        return $answers->to($request, new DocumentFactReader($paper, 'u1', DocumentFactsTest::$staff, ['expiry_date', 'issue_date'],
            function (string $key, mixed $value, string $decision) {
                DocumentFactsTest::$told[] = [$key, $value, $decision];
            }));
    }
}
