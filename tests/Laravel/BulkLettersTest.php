<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use Closure;
use DateTimeInterface;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase;
use RuntimeException;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\BulkLetters\BulkLetter;
use Shirahcan\AiClient\Laravel\BulkLetters\BulkLetterAnswers;
use Shirahcan\AiClient\Laravel\BulkLetters\BulkLetterHost;
use Shirahcan\AiClient\Laravel\BulkLetters\BulkLetterRoutes;
use Shirahcan\AiClient\Laravel\BulkLetters\BulkLetters;
use Shirahcan\AiClient\Laravel\BulkLetters\Cell;
use Shirahcan\AiClient\Laravel\BulkLetters\SendBulkLetterJob;
use Shirahcan\AiClient\Laravel\Fillable\CannotDoThat;
use Shirahcan\AiClient\Laravel\Fillable\FillableFiles;
use Shirahcan\AiClient\Laravel\Fillable\FillableNotices;
use Shirahcan\AiClient\Laravel\Fillable\FillableRequests;
use Shirahcan\AiClient\Laravel\Fillable\FillableTemplates;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableParticipant;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableRequest;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableVersion;
use Shirahcan\AiClient\Laravel\Fillable\SealFillableRequestJob;

/** 1.132.0 (Portify plan shared-document-tools-2-2026-12-26, 12): one letter, many people, nothing with a hole and nothing twice. */
class BulkLettersTest extends TestCase
{
    /** @var list<string> */
    public static array $told = [];

    /** @var array<string, string> */
    public static array $kept = [];

    public static ?FillableVersion $version = null;

    /** @var array{image: string}|array{typed: string}|null */
    public static ?array $mark = null;

    public static string $asking = 'user:1';

    private MockHandler $service;

    /** @var list<array<string, mixed>> */
    private array $asked = [];

    protected function getPackageProviders($app): array
    {
        return [AiClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        Queue::fake();
        [self::$told, self::$kept, self::$mark, self::$asking] = [[], [], ['typed' => 'Sam Okafor'], 'user:1'];
        $this->service = new MockHandler;
        $stack = HandlerStack::create($this->service);
        $stack->push(Middleware::history($this->asked));
        $this->app->instance(AiClient::class, new AiClient('https://ai.example.test', 'key', http: new Guzzle(['handler' => $stack])));
        $this->app->instance(FillableFiles::class, new class implements FillableFiles
        {
            public function put(string $bytes, string $filename): string
            {
                BulkLettersTest::$kept[$ref = 'file:'.count(BulkLettersTest::$kept)] = $bytes;

                return $ref;
            }

            public function get(string $ref): ?string
            {
                return BulkLettersTest::$kept[$ref] ?? null;
            }
        });
        $this->app->instance(FillableNotices::class, new class implements FillableNotices
        {
            public function invite(FillableParticipant $participant): void
            {
                BulkLettersTest::$told[] = "invite {$participant->name}";
            }

            public function ended(FillableRequest $request): void
            {
                BulkLettersTest::$told[] = "{$request->status} {$request->title}";
            }
        });
        $this->app->bind(BulkLetterHost::class, AnOffice::class);
        BulkLetterRoutes::mount('cases/{case}/letters', [OfficeController::class, 'letters']);
        self::$version = $this->version();
    }

    /** @param  list<string>  $signers */
    private function version(array $signers = ['consultant', 'worker']): FillableVersion
    {
        $at = fn (string $id, string $type, string $label, ?string $role, array $more = []) => $more + ['id' => $id, 'page' => 0,
            'rect' => [60, 100, 260, 116], 'type' => $type, 'label' => $label, 'role' => $role, 'required' => true];
        $blanks = [$at('worker_name', 'text', 'Full name', null), $at('start', 'date', 'Start date', null), $at('wage', 'number', 'Hourly wage', null),
            $at('company', 'text', 'Company', null), $at('note', 'text', 'Note', null, ['required' => false])];
        foreach ($signers as $who) {
            $blanks[] = $at("{$who}_sign", 'signature', ucfirst($who).' signature', $who);
        }

        return app(FillableTemplates::class)->check(app(FillableTemplates::class)->create('Offer letter'), '%PDF-offer', [['width' => 612, 'height' => 792]],
            [['key' => 'consultant', 'name' => 'Consultant'], ['key' => 'worker', 'name' => 'Worker'], ['key' => 'employer', 'name' => 'Employer']], $blanks, 'user:1');
    }

    private function json200(array $body): Response
    {
        return new Response(200, [], (string) json_encode($body));
    }

    private function refused(string $said, Closure $do): void
    {
        try {
            $do();
        } catch (CannotDoThat $e) {
            $this->assertStringContainsString($said, $e->getMessage());

            return;
        }
        $this->fail("Expected a refusal saying: {$said}");
    }

    private function start(): string
    {
        return $this->postJson('cases/c1/letters', ['template' => 't1'])->assertCreated()->json('data.letter.id');
    }

    /** A letter for Ana and Bo, everything known or said. */
    private function forTwo(): string
    {
        $id = $this->start();
        $this->putJson("cases/c1/letters/{$id}", ['choose' => ['w:1', 'w:2'], 'from' => ['start' => ['same' => '2027-02-01'], 'wage' => ['same' => '31.50']]])->assertOk();

        return $id;
    }

    private function send(string $id, int $people): TestResponse
    {
        return $this->postJson("cases/c1/letters/{$id}/send", ['people' => $people]);
    }

    private function work(string $personId): void
    {
        $this->app->call([new SendBulkLetterJob($personId), 'handle']);
    }

    /** @return list<string> person ids that were queued */
    private function queued(): array
    {
        return Queue::pushed(SendBulkLetterJob::class)->map(fn (SendBulkLetterJob $job) => $job->personId)->all();
    }

    public function test_each_person_gets_their_own_facts_and_a_hole_is_named(): void
    {
        $this->getJson('cases/c1/letters/offered')->assertOk()->assertJsonPath('data.templates.0.name', 'Offer letter')->assertJsonPath('data.people', 3);
        $id = $this->start();
        $shown = $this->putJson("cases/c1/letters/{$id}", ['choose' => ['w:1', 'w:3', 'w:nobody']])->assertOk()->json('data.letter');
        $this->assertSame([['consultant', 'me', true], ['worker', 'each', true]], array_map(fn ($p) => [$p['key'], $p['is'], $p['signs']], $shown['parts']));
        $this->assertSame(['Ana Lima', 'Cy Doe'], array_column($shown['people'], 'name'));
        $this->assertSame('Maple Farms', $shown['blanks'][3]['known']);
        $this->assertSame(['worker_name' => 'Ana Lima', 'company' => 'Maple Farms'], $shown['people'][0]['answers'] ?? null);
        $this->assertSame(['start', 'wage'], array_keys($shown['people'][0]['lacks']), 'a signature is not a hole: they give it');
        $this->assertSame('Write their email address.', $shown['people'][1]['lacks']['@email']);
        $this->send($id, 2)->assertStatus(422)->assertJsonPath('message', 'Nobody\'s copy is complete yet.');

        // The same for everybody, then one of them by hand, then back again.
        $ana = $shown['people'][0]['id'];
        $put = fn (array $body) => $this->putJson("cases/c1/letters/{$id}", $body)->assertOk()->json('data.letter.people.0');
        $this->assertSame([], $put(['from' => ['start' => ['same' => '2027-02-01'], 'wage' => ['same' => '31.50'], 'nothing' => ['same' => 'x']]])['lacks']);
        $this->assertSame('40', $put(['people' => [$ana => ['typed' => ['wage' => '40']]]])['answers']['wage']);
        $this->assertSame('31.50', $put(['people' => [$ana => ['typed' => ['wage' => null]]]])['answers']['wage']);
        $emptied = $put(['people' => [$ana => ['typed' => ['company' => '']]]]);
        $this->assertArrayHasKey('company', $emptied['lacks'], 'emptied on purpose is empty');
        $this->assertSame(['company'], $emptied['typed']);
        $this->putJson("cases/c1/letters/{$id}", ['from' => ['wage' => ['same' => 'lots']]])->assertStatus(422)->assertJsonPath('missing.wage', '"Hourly wage" takes a number.');
    }

    public function test_a_spreadsheet_is_taken_in_once_and_its_columns_are_a_proposal(): void
    {
        $id = $this->start();
        $url = "cases/c1/letters/{$id}";
        $this->post("{$url}/sheet", ['file' => UploadedFile::fake()->createWithContent('people.pdf', 'x')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->service->append($this->json200(['id' => 'run-1', 'status' => 'pending']));
        $this->post("{$url}/sheet", ['file' => UploadedFile::fake()->createWithContent('people.csv', "a,b\n")])->assertOk()->assertJsonPath('data.letter.sheet.status', 'reading');
        $said = (string) $this->asked[0]['request']->getBody();
        foreach (['The email address of the person', 'Full name (words)', 'Start date (a date)'] as $wanted) {
            $this->assertStringContainsString($wanted, $said);
        }

        $this->service->append($this->json200(['id' => 'run-1', 'status' => 'pending']), new Response(500, [], '{}'), $this->json200(['id' => 'run-1', 'status' => 'ready', 'table' => [
            'columns' => [['title' => 'First', 'kind' => 'text'], ['title' => 'Last', 'kind' => 'text'], ['title' => 'Mail', 'kind' => 'text'], ['title' => 'Starts', 'kind' => 'text'], ['title' => 'Pay', 'kind' => 'text']],
            'rows' => [['Ana', 'Lima', 'ANA@example.test', '3/4/2027', '$1,031.50'], ['Bo', 'Li', 'bo@example.test', '5/4/2027', '30'], ['Bo', 'Li again', 'bo@example.test', '', 'thirty']], 'left_out' => 2,
            'matches' => [['columns' => [0, 1], 'sure' => 'yes'], ['columns' => [2], 'sure' => 'yes'], ['columns' => [0, 1], 'sure' => 'yes'], ['columns' => [3], 'sure' => 'likely'], ['columns' => [4], 'sure' => 'yes'], null, null]]]));
        $this->getJson($url)->assertOk()->assertJsonPath('data.letter.sheet.status', 'reading');
        $this->getJson($url)->assertOk()->assertJsonPath('data.letter.sheet.status', 'reading');
        $shown = $this->getJson($url)->assertOk()->assertJsonPath('data.letter.sheet.status', 'ready')->assertJsonPath('data.letter.sheet.left_out', 2)->json('data.letter');
        $this->getJson($url)->assertOk()->assertJsonCount(3, 'data.letter.people');
        $this->assertCount(4, $this->asked, 'once it was taken in, nobody asks again');

        $this->assertSame(['Ana Lima', 'ana@example.test', '1031.50'], [$shown['people'][0]['name'], $shown['people'][0]['email'], $shown['people'][0]['answers']['wage']]);
        $this->assertSame([false, false, false, true, false], array_column($shown['sheet']['columns'], 'ask_order'), '3/4 and 5/4 do not say which is the month');
        $this->assertArrayHasKey('start', $shown['people'][0]['lacks'], 'so nobody guesses');
        $this->assertSame(2, $shown['people'][2]['twice']);
        $this->assertArrayHasKey('wage', $shown['people'][2]['lacks']);

        $after = $this->putJson($url, ['dates' => ['3' => 'dmy']])->assertOk()->json('data.letter.people');
        $this->assertSame('2027-04-03', $after[0]['answers']['start']);
        $this->putJson($url, ['email' => ['columns' => [9]]])->assertOk()->assertJsonPath('data.letter.email', null);
        $this->assertStringNotContainsString('bo@example.test', json_encode(DB::table('ai_bulk_letter_people')->get()), 'kept encrypted');

        // Choosing people instead lets the spreadsheet go.
        $this->putJson($url, ['choose' => ['w:1']])->assertOk()->assertJsonPath('data.letter.sheet', null)->assertJsonCount(1, 'data.letter.people')->assertJsonPath('data.letter.blanks.1.from', null);
    }

    public function test_a_spreadsheet_that_cannot_be_read_says_so(): void
    {
        $id = $this->start();
        foreach ([[$this->json200(['id' => 'r', 'status' => 'failed', 'error' => 'It is locked.']), 'It is locked.'], [new Response(404, [], '{}'), 'This spreadsheet is no longer here. Bring it again.']] as [$answer, $said]) {
            $this->service->append($this->json200(['id' => 'r', 'status' => 'pending']), $answer);
            $this->post("cases/c1/letters/{$id}/sheet", ['file' => UploadedFile::fake()->createWithContent('p.xlsx', 'x')])->assertOk();
            $this->getJson("cases/c1/letters/{$id}")->assertOk()->assertJsonPath('data.letter.sheet.problem', $said);
        }
    }

    public function test_everybody_is_sent_theirs_once_with_the_saved_signature(): void
    {
        $id = $this->forTwo();
        $url = "cases/c1/letters/{$id}";
        $this->putJson($url, ['choose' => ['w:1', 'w:2', 'w:3'], 'sign' => true, 'message' => 'Welcome'])->assertOk()->assertJsonPath('data.letter.may_sign', true);
        $this->send($id, 3)->assertStatus(422)->assertJsonPath('message', 'This changed since you looked: it would now go to 2, not 3. Look again, then send.');
        $this->assertSame([], $this->queued());
        $this->send($id, 2)->assertOk()->assertJsonPath('data.letter.status', 'sending')->assertJsonPath('data.letter.people.2.status', 'left_out')
            ->assertJsonPath('data.letter.people.2.problem', 'Write their email address.');
        $this->send($id, 2)->assertStatus(422)->assertJsonPath('message', 'This has already been sent.');
        $this->putJson($url, ['sign' => false])->assertStatus(422);

        [$ana, $bo] = $this->queued();
        $this->work($ana);
        $this->work($ana);
        $this->assertSame(['invite Ana Lima'], self::$told, 'the sender signed already and is asked nothing; she is asked once');
        $this->assertSame(1, FillableRequest::query()->count());
        $request = FillableRequest::query()->with('answers')->sole();
        $this->assertSame(['case:c1', 'Offer letter', 'Welcome', FillableRequest::IN_ORDER], [$request->subject_ref, $request->title, $request->message, $request->ordering]);
        $answers = $request->answers->pluck('value', 'blank_id');
        $this->assertSame(['Ana Lima', '31.50', ['typed' => 'Sam Okafor']], [$answers['worker_name'], $answers['wage'], $answers['consultant_sign']]);
        $this->assertStringContainsString(BulkLetters::SIGN_WORDS, $request->events()->pluck('details')->implode(''), 'the words are in the record');
        $this->assertSame('sending', BulkLetter::query()->value('status'));

        $this->work($bo);
        $this->getJson($url)->assertJsonPath('data.letter.status', 'sent')->assertJsonPath('data.letter.people.1.document_status', 'sent');
        $this->getJson('cases/c1/letters')->assertJsonPath('data.letters.0.sent', 2)->assertJsonPath('data.letters.0.people', 3)->assertJsonPath('data.letters.0.finished', 0);

        // A second letter to the same person is seen before it goes.
        $again = $this->getJson("cases/c1/letters/{$this->forTwo()}")->json('data.letter.people.0.before');
        $this->assertNotNull($again);
    }

    public function test_one_that_fails_never_stops_the_rest_and_can_be_tried_again(): void
    {
        $id = $this->forTwo();
        $this->putJson("cases/c1/letters/{$id}", ['sign' => true])->assertOk();
        $this->send($id, 2)->assertOk();
        [$ana, $bo] = $this->queued();
        self::$mark = null;
        $this->work($ana);
        $this->assertSame(0, FillableRequest::query()->count(), 'nothing is left half made');
        (new SendBulkLetterJob($bo))->failed(new RuntimeException('SQL: secret'));
        $this->getJson("cases/c1/letters/{$id}")->assertJsonPath('data.letter.status', 'sent')
            ->assertJsonPath('data.letter.people.0.problem', 'Your saved signature is no longer there. Save it again, then try again.')
            ->assertJsonPath('data.letter.people.1.problem', 'It could not be sent just now. Try again in a few minutes.');

        self::$mark = ['typed' => 'Sam Okafor'];
        $this->postJson("cases/c1/letters/{$id}/again")->assertOk()->assertJsonPath('data.letter.status', 'sending');
        $this->work($ana);
        $this->work($bo);
        $this->assertSame(['invite Ana Lima', 'invite Bo Li'], self::$told);
        $this->postJson("cases/c1/letters/{$id}/again")->assertStatus(422);
    }

    public function test_what_has_not_gone_can_be_stopped(): void
    {
        config(['ai-client.bulk_letters.a_minute' => 1]);
        $id = $this->forTwo();
        $this->send($id, 2)->assertOk();
        $this->assertNotNull(Queue::pushed(SendBulkLetterJob::class)[1]->delay, 'a mail provider is not flooded');
        [$ana, $bo] = $this->queued();
        $this->work($ana);
        $this->assertSame(['invite Sam Okafor'], self::$told, 'without the saved signature the sender signs each, first');
        $this->postJson("cases/c1/letters/{$id}/cancel")->assertOk()->assertJsonPath('data.letter.status', 'cancelled')->assertJsonPath('data.letter.people.0.status', 'sent');
        $this->work($bo);
        $this->assertSame(1, FillableRequest::query()->count());
        $this->postJson("cases/c1/letters/{$id}/cancel")->assertStatus(422);
    }

    public function test_whoever_was_left_out_is_sent_theirs_later_and_only_once(): void
    {
        $id = $this->forTwo();
        $ids = array_column($this->getJson("cases/c1/letters/{$id}")->json('data.letter.people'), 'id');
        $this->putJson("cases/c1/letters/{$id}", ['last_day' => now()->addDays(3)->toDateString(), 'people' => [$ids[1] => ['typed' => ['wage' => '40', 'start' => '']]]])->assertOk();
        $this->postJson("cases/c1/letters/{$id}/rest")->assertStatus(422);
        $this->send($id, 1)->assertOk();
        $this->postJson("cases/c1/letters/{$id}/rest")->assertStatus(422);
        array_map($this->work(...), $this->queued());
        $this->getJson("cases/c1/letters/{$id}")->assertJsonPath('data.letter.may_send_rest', true)->assertJsonPath('data.letter.later', null);

        Carbon::setTestNow(now()->addDays(5));
        $rest = $this->postJson("cases/c1/letters/{$id}/rest")->assertCreated()->assertJsonPath('data.letter.status', 'draft')->assertJsonPath('data.letter.last_day', null)->json('data.letter');
        $this->assertSame([['Bo Li'], '40', ['same' => '2027-02-01']], [array_column($rest['people'], 'name'), $rest['people'][0]['answers']['wage'], $rest['blanks'][1]['from']]);
        // Pressed again it is the same draft, and nobody else begins a second one.
        $this->postJson("cases/c1/letters/{$id}/rest")->assertJsonPath('data.letter.id', $rest['id']);
        $this->getJson("cases/c1/letters/{$id}")->assertJsonPath('data.letter.may_send_rest', false)->assertJsonPath('data.letter.later', ['id' => $rest['id'], 'status' => 'draft']);
        self::$asking = 'user:2';
        $this->postJson("cases/c1/letters/{$id}/rest")->assertStatus(422);
        self::$asking = 'user:1';

        $this->putJson("cases/c1/letters/{$rest['id']}", ['people' => [$rest['people'][0]['id'] => ['typed' => ['start' => '2027-03-01']]]])->assertOk();
        $this->send($rest['id'], 1)->assertOk();
        $this->postJson("cases/c1/letters/{$id}/rest")->assertStatus(422);
    }

    public function test_what_was_stopped_can_go_later_until_it_is_emptied(): void
    {
        $id = $this->forTwo();
        $this->send($id, 2)->assertOk();
        $this->work($this->queued()[0]);
        $this->postJson("cases/c1/letters/{$id}/cancel")->assertOk();
        $rest = $this->postJson("cases/c1/letters/{$id}/rest")->assertCreated()->json('data.letter');
        $this->assertSame(['Bo Li'], array_column($rest['people'], 'name'));
        $this->deleteJson("cases/c1/letters/{$rest['id']}")->assertOk();

        Carbon::setTestNow(now()->addDays(31));
        $this->artisan('ai:bulk-letters-purge')->assertSuccessful();
        $this->getJson("cases/c1/letters/{$id}")->assertJsonPath('data.letter.may_send_rest', false);
        $this->postJson("cases/c1/letters/{$id}/rest")->assertStatus(422);
    }

    public function test_a_letter_nobody_signs_goes_as_it_is_and_says_nothing_about_signing(): void
    {
        self::$version = $this->version([]);
        $id = $this->forTwo();
        $this->getJson("cases/c1/letters/{$id}")->assertJsonPath('data.letter.may_sign', false)->assertJsonPath('data.letter.parts', []);
        $this->putJson("cases/c1/letters/{$id}", ['last_day' => now()->addDays(5)->format('Y-m-d')])->assertOk();
        $this->send($id, 2)->assertOk();
        $this->work($this->queued()[0]);
        $request = FillableRequest::query()->sole();
        $this->assertSame([FillableRequest::SEALING, true, null], [$request->status, $request->isLetter(), $request->expires_at]);
        $this->service->append($this->json200(['pdf' => base64_encode('%PDF-done'), 'sha256' => hash('sha256', '%PDF-done')]));
        $this->app->call([new SealFillableRequestJob((string) $request->id), 'handle']);
        $this->assertSame(['completed Offer letter'], self::$told);
        $said = (string) $this->asked[0]['request']->getBody();
        $this->assertStringContainsString('Ana Lima', $said);
        $this->assertStringNotContainsStringIgnoringCase('sign', $said);

        // Forgetting to say so is still refused.
        $draft = app(FillableRequests::class)->draft(self::$version, 'user:1', 'T', [['name' => 'Ana', 'does' => 'copy']]);
        app(FillableRequests::class)->prefill($draft, ['worker_name' => 'A', 'start' => '2027-01-01', 'wage' => '1', 'company' => 'M']);
        $this->refused('', fn () => app(FillableRequests::class)->send($draft));
    }

    public function test_somebody_else_who_signs_every_copy_is_named_first(): void
    {
        self::$version = $this->version(['employer', 'worker']);
        $id = $this->forTwo();
        $this->send($id, 2)->assertStatus(422)->assertJsonPath('message', 'Say who "Employer" is.');
        $put = fn (array $employer) => $this->putJson("cases/c1/letters/{$id}", ['roles' => ['employer' => $employer]])->assertOk();
        $put(['is' => 'each']);
        $this->send($id, 2)->assertStatus(422)->assertJsonPath('message', 'Each person can only be one of the people in the document.');
        $put(['is' => 'other', 'name' => 'Erin Boss', 'email' => 'nope']);
        $this->send($id, 2)->assertStatus(422)->assertJsonPath('message', 'Write the name and email address of "Employer".');
        $put(['is' => 'other', 'name' => 'Erin Boss', 'email' => 'erin@example.test']);
        $this->putJson("cases/c1/letters/{$id}", ['sign' => true])->assertJsonPath('data.letter.may_sign', false)
            ->assertJsonPath('data.letter.parts.1.other', ['name' => 'Erin Boss', 'email' => 'erin@example.test'])->assertJsonPath('data.letter.parts.1.name', 'Employer');
        $this->send($id, 2)->assertStatus(422);
        $this->putJson("cases/c1/letters/{$id}", ['sign' => false]);
        $this->send($id, 2)->assertOk();
        $this->work($this->queued()[0]);
        $this->assertSame(['invite Erin Boss'], self::$told);
    }

    public function test_it_can_be_looked_at_before_it_goes_and_nothing_is_kept(): void
    {
        $id = $this->forTwo();
        $this->putJson("cases/c1/letters/{$id}", ['sign' => true]);
        $ana = $this->getJson("cases/c1/letters/{$id}")->json('data.letter.people.0.id');
        $this->service->append($this->json200(['pdf' => base64_encode('%PDF-look'), 'sha256' => hash('sha256', '%PDF-look')]));
        $this->get("cases/c1/letters/{$id}/look/{$ana}")->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertContent('%PDF-look');
        $said = (string) $this->asked[0]['request']->getBody();
        $this->assertStringContainsString('Ana Lima', $said);
        $this->assertStringContainsString('Sam Okafor', $said);
        $this->assertSame(0, FillableRequest::query()->count());
    }

    public function test_a_draft_is_its_own_persons_and_a_case_sees_only_its_letters(): void
    {
        $id = $this->forTwo();
        $this->getJson("cases/c2/letters/{$id}")->assertNotFound();
        self::$asking = 'user:2';
        $this->getJson("cases/c1/letters/{$id}")->assertNotFound();
        $this->getJson('cases/c1/letters')->assertJsonPath('data.letters', []);
        self::$asking = 'user:1';
        $this->send($id, 2)->assertOk();
        self::$asking = 'user:2';
        $this->getJson("cases/c1/letters/{$id}")->assertOk();
        $this->deleteJson("cases/c1/letters/{$id}")->assertStatus(422);
    }

    public function test_what_is_left_behind_is_emptied(): void
    {
        $left = $this->forTwo();
        $sent = $this->forTwo();
        $this->send($sent, 2)->assertOk();
        array_map($this->work(...), $this->queued());
        $this->artisan('ai:bulk-letters-purge')->assertSuccessful();
        $this->assertSame(2, BulkLetter::query()->count());
        Carbon::setTestNow(now()->addDays(31));
        $this->artisan('ai:bulk-letters-purge')->expectsOutputToContain('1 draft(s) deleted, 1 letter(s) emptied.');
        $this->assertNull(BulkLetter::query()->find($left));
        $kept = BulkLetter::query()->sole()->people()->first();
        $this->assertSame(['Ana Lima', []], [$kept->ready['name'], $kept->ready['answers']]);
        $this->assertSame(2, FillableRequest::query()->count(), 'the documents themselves stay');
    }

    public function test_a_cell_is_never_guessed_at(): void
    {
        $as = fn (string $type, string $words, ?string $order = null) => Cell::as(['type' => $type, 'options' => ['Full time', 'Part time']], $words, $order);
        foreach ([['date', '2027-02-01', '2027-02-01'], ['date', 'February 1, 2027', '2027-02-01'], ['date', '1 Feb 2027', '2027-02-01'], ['date', 'February 30, 2027', 'February 30, 2027'],
            ['date', 'soon', 'soon'], ['date', '3/4/2027', '3/4/2027'], ['number', 'CA$1,250.00', '1250.00'], ['number', '31,50', '31.50'], ['number', '30 to 40', '30 to 40'], ['checkbox', 'Yes', true],
            ['checkbox', 'maybe', 'maybe'], ['choice', 'full TIME', 'Full time'], ['choice', 'casual', 'casual'], ['text', '2027-02-01', 'February 1, 2027'], ['text', ' Ana ', 'Ana'], ['text', ' ', null]] as [$type, $words, $is]) {
            $this->assertSame($is, $as($type, $words), "{$type} {$words}");
        }
        $this->assertSame(['2027-04-03', '2027-03-04'], [$as('date', '3/4/2027', 'dmy'), $as('date', '3/4/2027', 'mdy')]);
        $this->assertSame(['dmy', 'mdy', 'ask', 'ask', null], array_map(Cell::order(...), [['3/4/2027', '25/4/2027'], ['3/4/2027', '4/25/2027'], ['3/4/2027'], ['25/4/2027', '4/25/2027'], ['', '2027-01-01']]));
    }
}

class OfficeController extends Controller
{
    public function letters(\Illuminate\Http\Request $request, string $case): mixed
    {
        return app(BulkLetterAnswers::class)->to($request, "case:{$case}", BulkLettersTest::$asking);
    }
}

class AnOffice implements BulkLetterHost
{
    public function templates(string $subjectRef, string $askedBy): array
    {
        return [['id' => 't1', 'name' => 'Offer letter']];
    }

    public function version(string $subjectRef, string $askedBy, string $templateId): FillableVersion
    {
        return BulkLettersTest::$version;
    }

    public function parts(FillableVersion $version): array
    {
        return ['me' => 'consultant', 'each' => 'worker'];
    }

    public function people(string $subjectRef): array
    {
        return [['ref' => 'w:1', 'name' => 'Ana Lima', 'email' => 'ana@example.test'], ['ref' => 'w:2', 'name' => 'Bo Li', 'email' => 'bo@example.test'], ['ref' => 'w:3', 'name' => 'Cy Doe', 'email' => null]];
    }

    public function answers(string $subjectRef, string $askedBy, array $blanks, ?string $personRef): array
    {
        return $personRef === null ? ['company' => 'Maple Farms'] : ['worker_name' => array_column($this->people($subjectRef), 'name', 'ref')[$personRef]];
    }

    public function me(string $askedBy): array
    {
        return ['name' => 'Sam Okafor', 'email' => 'sam@example.test', 'person_ref' => $askedBy];
    }

    public function mark(string $subjectRef, string $askedBy): ?array
    {
        return BulkLettersTest::$mark;
    }

    public function endOf(string $day): DateTimeInterface
    {
        return Carbon::parse($day)->endOfDay();
    }
}
