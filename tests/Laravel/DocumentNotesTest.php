<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\AiDocuments;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;
use Shirahcan\AiClient\Laravel\DocumentNotes\DocumentNoteAnswers;
use Shirahcan\AiClient\Laravel\DocumentNotes\DocumentNoteReader;
use Shirahcan\AiClient\Laravel\DocumentNotes\DocumentNoteRoutes;
use Shirahcan\AiClient\Laravel\DocumentNotes\DocumentNotes;

/** 1.121.0: notes on a page. The team's until sent, answered by whoever they were sent to, never a change to the file. */
class DocumentNotesTest extends TestCase
{
    public static bool $team = true;

    public static bool $mayWrite = true;

    public static ?string $sentTo = 'Maria Garcia';

    public static ?\Closure $file = null;

    public static bool $drafts = false;

    /** @var list<array{string, string}> */
    public static array $happened = [];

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
        [self::$team, self::$mayWrite, self::$sentTo, self::$happened, self::$file, self::$drafts] = [true, true, 'Maria Garcia', [], null, false];
        DocumentNoteRoutes::mount('papers/{paper}/notes', [PaperNotesController::class, 'notes']);
    }

    /** @param  array<string, mixed>  $with */
    private function add(array $with = []): string
    {
        $this->postJson('papers/p1/notes', $with + ['page' => 4, 'x' => 0.6, 'y' => 0.8, 'text' => 'Sign here'])->assertOk();

        return (string) DB::table(DocumentNotes::TABLE)->orderByDesc('id')->value('id');
    }

    public function test_a_note_keeps_its_place_and_its_words_are_encrypted(): void
    {
        $this->add();
        $this->add(['page' => 2, 'x' => 0.9, 'y' => 0.1, 'w' => 0.5, 'h' => 0.05, 'text' => 'Date missing']);

        $this->assertStringNotContainsString('Sign here', (string) json_encode(DB::table(DocumentNotes::TABLE)->get()));
        $r = $this->getJson('papers/p1/notes')->assertOk()->assertJsonPath('data.sent_to', 'Maria Garcia')
            // In reading order; the box ends at the page's edge.
            ->assertJsonPath('data.notes.0.text', 'Date missing')->assertJsonPath('data.notes.0.w', 0.1)
            ->assertJsonPath('data.notes.1.page', 4)->assertJsonPath('data.notes.1.x', 0.6)->assertJsonPath('data.notes.1.w', null)
            ->assertJsonPath('data.notes.1.by', 'Name of staff-1')->assertJsonPath('data.notes.1.mine', true)->assertJsonPath('data.notes.1.sent_at', null);
        $this->assertStringNotContainsString('"staff-1"', (string) $r->getContent(), 'an account id never reaches the page');
    }

    public function test_the_other_side_sees_it_only_once_sent_and_never_what_the_team_said_before(): void
    {
        $id = $this->add();
        $kept = $this->add(['text' => 'Ask the partner about this first']);
        $this->postJson("papers/p1/notes/$id/answers", ['text' => 'She always forgets this'])->assertOk();
        $this->assertSame([], self::$happened, 'nothing among the team is anybody else\'s news');

        self::$team = false;
        $this->getJson('papers/p1/notes')->assertJsonCount(0, 'data.notes');
        $this->postJson("papers/p1/notes/$id/answers", ['text' => 'hello'])->assertNotFound();

        self::$team = true;
        $this->postJson('papers/p1/notes/send', ['ids' => [$id]])->assertOk();
        $this->assertSame([['sent', $id]], self::$happened);

        self::$team = false;
        $r = $this->getJson('papers/p1/notes')->assertJsonCount(1, 'data.notes')->assertJsonPath('data.notes.0.answers', [])->assertJsonPath('data.sent_to', null);
        $this->assertStringNotContainsString('always forgets', (string) $r->getContent());
        $this->postJson("papers/p1/notes/$id/answers", ['text' => 'Signed, sending it again'])->assertOk()->assertJsonPath('data.notes.0.answers.0.by_team', false);
        $this->putJson("papers/p1/notes/$id/done", ['done' => true])->assertOk();
        $this->assertSame(['answered', $id], self::$happened[1]);
        $this->assertSame([[], ['p1' => 1]], [$this->notes()->open(['p1', 'p2'], false), $this->notes()->open(['p1', 'p2'], true)]);

        $this->assertSame(['p1' => ['open' => 0, 'all' => 1]], $this->notes()->tally(['p1', 'p2'], false));

        // They cannot place, send, reword or remove one, nor reach a private one.
        foreach ([['POST', ''], ['POST', '/send'], ['PUT', "/$id"], ['DELETE', "/$id"]] as [$method, $end]) {
            $this->json($method, 'papers/p1/notes'.$end, ['page' => 1, 'x' => 0, 'y' => 0, 'text' => 'x'])->assertForbidden();
        }
        $this->putJson("papers/p1/notes/$kept/done", ['done' => true])->assertNotFound();
        self::$team = true;
        $this->getJson('papers/p1/notes')->assertJsonPath('data.notes.0.answers.0.team_only', true)->assertJsonPath('data.notes.0.answers.1.team_only', false);
    }

    public function test_a_sent_note_keeps_its_words_and_sending_takes_every_open_private_one(): void
    {
        [$one, $two, $finished] = [$this->add(), $this->add(['text' => 'And here']), $this->add(['text' => 'Old'])];
        $this->putJson("papers/p1/notes/$one", ['text' => 'Please sign here'])->assertOk()->assertJsonPath('data.notes.0.text', 'Please sign here');
        $this->putJson("papers/p1/notes/$finished/done", ['done' => true])->assertOk();
        $this->postJson('papers/p1/notes/send')->assertOk();

        $this->assertSame([['sent', $one], ['sent', $two]], self::$happened);
        $this->putJson("papers/p1/notes/$one", ['text' => 'Something else'])->assertStatus(409);
        $this->postJson('papers/p1/notes/send')->assertOk();
        $this->assertCount(2, self::$happened, 'nothing is sent twice');

        self::$sentTo = null;
        $this->postJson('papers/p1/notes/send')->assertStatus(422);
    }

    public function test_a_note_of_another_file_is_not_found_and_a_file_that_goes_takes_its_notes(): void
    {
        $id = $this->add();
        $this->postJson("papers/p1/notes/$id/answers", ['text' => 'ok'])->assertOk();
        $this->deleteJson("papers/p2/notes/$id")->assertNotFound();

        self::$mayWrite = false;
        $this->deleteJson("papers/p1/notes/$id")->assertForbidden();
        $this->getJson('papers/p1/notes')->assertOk()->assertJsonPath('data.may_write', false);

        $this->notes()->forget('p1');
        $this->assertSame([0, 0], [DB::table(DocumentNotes::TABLE)->count(), DB::table(DocumentNotes::ANSWERS)->count()]);
    }

    public function test_a_place_off_the_page_and_an_empty_note_are_refused(): void
    {
        foreach ([['x' => 1.2], ['page' => 0], ['w' => 0.2], ['text' => ' '], ['text' => str_repeat('a', 2001)]] as $bad) {
            $this->postJson('papers/p1/notes', $bad + ['page' => 1, 'x' => 0.5, 'y' => 0.5, 'text' => 'ok'])->assertStatus(422);
        }
        $this->assertSame(0, DB::table(DocumentNotes::TABLE)->count());
    }

    public function test_a_copy_has_what_this_person_sees_and_only_where_the_product_gives_the_file(): void
    {
        $this->add();
        $sent = $this->add(['page' => 5, 'text' => 'And the date']);
        $this->postJson('papers/p1/notes/send', ['ids' => [$sent]])->assertOk();
        $this->getJson('papers/p1/notes')->assertJsonPath('data.copy', false);
        $this->getJson('papers/p1/notes/copy')->assertNotFound();

        DB::table(DocumentNotes::TABLE)->update(['created_at' => '2026-12-26 05:40:00']);
        self::$file = fn () => ["PK\x03\x04 a Word file", 'Lease draft.docx'];
        $asked = [];
        $this->mock(AiDocuments::class, function ($m) use (&$asked) {
            $m->shouldReceive('asPdf')->with("PK\x03\x04 a Word file", 'Lease draft.docx')->andReturn('%PDF-laid out');
            $m->shouldReceive('withNotes')->andReturnUsing(function (...$with) use (&$asked) {
                $asked[] = $with;

                return '%PDF-copy';
            });
        });
        $this->getJson('papers/p1/notes')->assertJsonPath('data.copy', true);
        $this->getJson('papers/p1/notes/copy?tz=America/Toronto')->assertOk()->assertJsonPath('data', ['name' => 'Lease draft (notes).pdf', 'pdf' => base64_encode('%PDF-copy')]);
        self::$team = false;
        self::$mayWrite = false;
        $this->getJson('papers/p1/notes/copy?locale=fr&tz=nowhere')->assertOk();

        [[$pdf, , $team, $title], [, , $client, $titre]] = $asked;
        $this->assertSame(['%PDF-laid out', 'Notes on Lease draft.docx', 'Notes sur Lease draft.docx'], [$pdf, $title, $titre]);
        $this->assertSame([['Sign here', 'Only your team', 'Dec 26, 2026, 12:40 AM'], ['And the date', null, 'Dec 26, 2026, 12:40 AM']],
            array_map(fn ($n) => [$n['text'], $n['flag'], $n['at']], $team));
        $this->assertSame(['And the date'], array_column($client, 'text'));
    }

    public function test_a_copy_that_cannot_be_made_says_why_or_that_nothing_changed(): void
    {
        $this->add();
        self::$file = fn () => ['%PDF-locked', 'a.pdf'];
        $this->mock(AiDocuments::class)->shouldReceive('withNotes')
            ->andThrow(new AiRequestRefusedException('The PDF is password-protected.'))->once();
        $this->getJson('papers/p1/notes/copy')->assertStatus(422)->assertJsonPath('message', 'The PDF is password-protected.');
        self::$file = fn () => throw new \RuntimeException('disk secret');
        $this->assertStringNotContainsString('disk', (string) $this->getJson('papers/p1/notes/copy')->assertStatus(503)->getContent());
    }

    public function test_a_drafted_note_is_proposed_to_the_one_who_asked_and_kept_nowhere(): void
    {
        $this->getJson('papers/p1/notes')->assertJsonPath('data.drafts', false);
        self::$file = fn () => ['%PDF-lease', 'lease.pdf'];
        $this->postJson('papers/p1/notes/draft', ['page' => 4, 'x' => 0.6, 'y' => 0.8])->assertForbidden();

        self::$drafts = true;
        $this->getJson('papers/p1/notes')->assertJsonPath('data.drafts', true);
        $this->mock(AiDocuments::class, function ($m) {
            $m->shouldReceive('noteDraft')->once()->with('%PDF-lease', 'document.pdf', ['page' => 4, 'x' => 0.6, 'y' => 0.8, 'w' => null, 'h' => null], 'Lease', 'sign', 'fr')
                ->andReturn(['id' => 'run-1', 'status' => 'queued', 'note' => null]);
            $m->shouldReceive('noteDraftStatus')->twice()->with('run-1')
                ->andReturn(['id' => 'run-1', 'status' => 'running', 'note' => null], ['id' => 'run-1', 'status' => 'ready', 'note' => 'Signez ici.']);
        });
        $draft = $this->postJson('papers/p1/notes/draft', ['page' => 4, 'x' => 0.6, 'y' => 0.8, 'text' => ' sign ', 'locale' => 'fr'])
            ->assertOk()->assertJsonPath('data.ready', false)->assertJsonMissingPath('data.pending')->json('data.draft');
        $this->assertStringNotContainsString('run-1', $draft);
        // Still being written: 202 `pending`, so whoever asks may ask the same address again.
        $this->getJson('papers/p1/notes/draft?draft='.urlencode($draft))->assertStatus(202)->assertJsonPath('data.pending', true)->assertJsonPath('data.ready', false);
        $this->getJson('papers/p1/notes/draft?draft='.urlencode($draft))->assertOk()->assertJsonMissingPath('data.pending')->assertJsonPath('data.ready', true)->assertJsonPath('data.text', 'Signez ici.');
        $this->assertSame(0, DB::table(DocumentNotes::TABLE)->count());

        $this->getJson('papers/p2/notes/draft?draft='.urlencode($draft))->assertNotFound();
        $this->getJson('papers/p1/notes/draft?draft=made-up')->assertNotFound();
        self::$team = false;
        $this->getJson('papers/p1/notes')->assertJsonPath('data.drafts', false);
        $this->getJson('papers/p1/notes/draft?draft='.urlencode($draft))->assertForbidden();
    }

    public function test_paused_ai_says_write_it_yourself(): void
    {
        self::$file = fn () => ['%PDF-lease', 'lease.pdf'];
        self::$drafts = true;
        AiClient::pauseWhen(fn () => 'a test session');
        try {
            $this->app->instance(AiDocuments::class, new AiDocuments(new AiClient('https://ai.test', 'k')));
            $this->postJson('papers/p1/notes/draft', ['page' => 1, 'x' => 0.5, 'y' => 0.5])->assertStatus(503)
                ->assertJsonPath('message', 'A note cannot be drafted right now. You can write it yourself.');
        } finally {
            AiClient::pauseWhen(null);
        }
    }

    private function notes(): DocumentNotes
    {
        return $this->app->make(DocumentNotes::class);
    }
}

class PaperNotesController
{
    public function notes(Request $request, string $paper, DocumentNoteAnswers $answers)
    {
        return $answers->to($request, new DocumentNoteReader($paper, DocumentNotesTest::$team ? 'staff-1' : 'client-1', team: DocumentNotesTest::$team,
            mayWrite: DocumentNotesTest::$mayWrite, names: fn (array $ids) => array_combine($ids, array_map(fn ($i) => "Name of $i", $ids)),
            sentTo: DocumentNotesTest::$sentTo, happened: function (string $what, string $id) {
                DocumentNotesTest::$happened[] = [$what, $id];
            }, file: DocumentNotesTest::$file, drafts: DocumentNotesTest::$drafts, about: 'Lease'));
    }
}
