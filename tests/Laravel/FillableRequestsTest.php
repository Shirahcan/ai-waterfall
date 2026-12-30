<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use Closure;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Orchestra\Testbench\TestCase;
use RuntimeException;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\Fillable\AnswerSheet;
use Shirahcan\AiClient\Laravel\Fillable\CannotDoThat;
use Shirahcan\AiClient\Laravel\Fillable\FillableFiles;
use Shirahcan\AiClient\Laravel\Fillable\FillableNotices;
use Shirahcan\AiClient\Laravel\Fillable\FillableRequests;
use Shirahcan\AiClient\Laravel\Fillable\FillableTemplates;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableParticipant;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableRequest;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableVersion;
use Shirahcan\AiClient\Laravel\Fillable\DigitalSeal;
use Shirahcan\AiClient\Laravel\Fillable\PaperCopy;
use Shirahcan\AiClient\Laravel\Fillable\SealFillableRequestJob;
use Shirahcan\AiClient\Laravel\Fillable\Trail;

/** 1.108.0 (Portify plan fillable-documents-2026-12-24, 04b): who may act, when, and what stops them; then the sealed file. */
class FillableRequestsTest extends TestCase
{
    /** @var list<string> */
    public array $told = [];

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    /** @var array<string, string> */
    public array $kept = [];

    protected function getPackageProviders($app): array
    {
        return [AiClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        Queue::fake();
        $this->app->instance(FillableFiles::class, new class($this) implements FillableFiles
        {
            public function __construct(private FillableRequestsTest $test) {}

            public function put(string $bytes, string $filename): string
            {
                $this->test->kept[$ref = 'file:'.count($this->test->kept)] = $bytes;

                return $ref;
            }

            public function get(string $ref): ?string
            {
                return $this->test->kept[$ref] ?? null;
            }
        });
        $this->app->instance(FillableNotices::class, new class($this) implements FillableNotices
        {
            public function __construct(private FillableRequestsTest $test) {}

            public function invite(FillableParticipant $participant): void
            {
                $this->test->told[] = "invite {$participant->name}";
            }

            public function ended(FillableRequest $request): void
            {
                $this->test->told[] = $request->status;
            }
        });
    }

    private function version(): FillableVersion
    {
        $at = fn (string $id, string $type, string $label, ?string $role, array $more = []) => $more + ['id' => $id, 'page' => 0,
            'rect' => [60, 100, 260, 116], 'type' => $type, 'label' => $label, 'role' => $role, 'required' => true];

        return app(FillableTemplates::class)->check(app(FillableTemplates::class)->create('Retainer'), '%PDF-fixed', [['width' => 612, 'height' => 792]],
            [['key' => 'client', 'name' => 'Client'], ['key' => 'consultant', 'name' => 'Consultant']], [
                $at('fee', 'number', 'Fee', null),
                $at('name', 'text', 'Full name', 'client'),
                $at('again', 'text', 'Full name, page 2', 'client', ['same_as' => 'name']),
                $at('yes', 'checkbox', 'Yes', 'client', ['group' => 'Ever refused?', 'group_takes' => 'one']),
                $at('no', 'checkbox', 'No', 'client', ['group' => 'Ever refused?', 'group_takes' => 'one']),
                $at('why', 'long_text', 'Tell us why', 'client', ['show_when' => ['blank' => 'yes', 'is' => true]]),
                $at('sign', 'signature', 'Client signature', 'client'),
                $at('csign', 'signature', 'Consultant signature', 'consultant'),
            ], 'consultant:12');
    }

    private function draft(string $ordering = FillableRequest::IN_ORDER, array $options = []): FillableRequest
    {
        return $this->flow()->draft($this->version(), 'consultant:12', 'Retainer for Ana', [
            ['name' => 'Ana Lima', 'role' => 'client', 'email' => 'ana@example.test', 'on_behalf_of' => 'Leo Lima, a minor'],
            ['name' => 'Sam Okafor', 'role' => 'consultant'],
            ['name' => 'Office', 'does' => 'copy'],
        ], $options + ['ordering' => $ordering, 'subject_ref' => 'case:88']);
    }

    private function flow(): FillableRequests
    {
        return app(FillableRequests::class);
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

    public function test_one_after_another_each_person_fills_only_their_part_and_the_last_one_makes_it_ready_to_seal(): void
    {
        $request = $this->draft();
        [$ana, $sam] = $request->participants()->get()->all();
        $this->refused('Finish your own part first: Fill in "Fee".', fn () => $this->flow()->send($request));
        $this->refused('Only the person themself can sign', fn () => $this->flow()->prefill($request, ['sign' => ['typed' => 'Ana']]));
        $this->flow()->prefill($request, ['fee' => '4500.00']);
        $this->flow()->prefill($request, ['name' => 'Anna Lima'], 'suggested');
        $this->refused('has not been sent', fn () => $this->flow()->answer($ana, ['name' => 'Ana']));
        $this->flow()->send($request);
        $this->assertSame(['invite Ana Lima'], $this->told);
        $this->refused('not your turn', fn () => $this->flow()->answer($sam, ['csign' => ['typed' => 'Sam']]));
        $this->refused('already been sent', fn () => $this->flow()->prefill($request, ['fee' => '1']));

        $this->flow()->opened($ana);
        $this->refused('not yours', fn () => $this->flow()->answer($ana, ['csign' => ['typed' => 'Sam']]));
        $this->refused('not yours', fn () => $this->flow()->answer($ana, ['fee' => '1']));
        $this->flow()->answer($ana, ['yes' => true]);
        $this->flow()->answer($ana, ['no' => true]);
        $this->assertFalse((new AnswerSheet($request))->value('yes'), 'ticking one clears the other');
        $this->refused('Check the suggestion for "Full name".', fn () => $this->flow()->finish($ana, 'I agree'));
        $this->flow()->answer($ana, ['yes' => true, 'again' => 'Ana Lima']);  // typed at the repeat, kept at the first
        $this->refused('Fill in "Tell us why". Fill in "Client signature".', fn () => $this->flow()->finish($ana, 'I agree'));
        $this->flow()->answer($ana, ['no' => true, 'sign' => ['typed' => 'Ana Lima']]);
        $this->flow()->finish($ana, 'I agree', ['Emailed link and one-time code'], ['ip' => '203.0.113.9']);
        $this->refused('already finished', fn () => $this->flow()->answer($ana, ['name' => 'Somebody Else']));
        $this->assertSame(['invite Ana Lima', 'invite Sam Okafor'], $this->told);

        $this->flow()->answer($sam, ['csign' => ['typed' => 'Sam Okafor']]);
        $this->assertSame(FillableRequest::SEALING, $this->flow()->finish($sam, 'I agree')->status);
        Queue::assertPushed(SealFillableRequestJob::class, 1);
        $this->refused('Everybody has finished', fn () => $this->flow()->cancel($request, 'too late'));
        $this->seal($request);
    }

    private function seal(FillableRequest $request): void
    {
        $filled = ['pdf' => base64_encode('%PDF-sealed'), 'sha256' => hash('sha256', '%PDF-sealed')];
        $stack = HandlerStack::create(new MockHandler([new Response(503, [], '{"message":"busy"}'), new Response(200, [], json_encode($filled))]));
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(AiClient::class, new AiClient('http://127.0.0.1:8007', 'k', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/'])));
        $run = fn () => $this->app->call([new SealFillableRequestJob((string) $request->id), 'handle']);

        foreach (['name' => '"Mallory"', 'fee' => '"9000"'] as $blank => $changed) {
            $kept = DB::table('fillable_answers')->where('blank_id', $blank)->value('value');
            DB::table('fillable_answers')->where('blank_id', $blank)->update(['value' => encrypt($changed, false)]);
            $this->fails('were changed', $run);
            DB::table('fillable_answers')->where('blank_id', $blank)->update(['value' => $kept]);
        }
        $this->fails('busy', $run);
        $this->assertSame(FillableRequest::SEALING, $request->refresh()->status, 'a failure keeps everything and can be tried again');

        $run();
        $run();
        $request->refresh();
        $this->assertSame([FillableRequest::COMPLETED, hash('sha256', '%PDF-sealed'), '%PDF-sealed'],
            [$request->status, $request->result_sha256, $this->kept[$request->result_ref]]);
        $this->assertSame(['completed'], array_slice($this->told, 2), 'told once');
        $body = (string) $this->sent[1]['request']->getBody();
        foreach (['4500.00', 'Ana Lima', 'Leo Lima, a minor', 'Emailed link and one-time code', '203.0.113.9', 'I agree'] as $said) {
            $this->assertStringContainsString($said, $body);
        }
        $this->assertMatchesRegularExpression('/"id":"again"[^}]*"value":"Ana Lima"/', $body, 'a repeat is printed too');
        $this->assertStringNotContainsString('"id":"why"', $body);
        $this->assertStringNotContainsString('Office', $body, 'somebody who only gets a copy signed nothing');
        $this->assertTrue(app(Trail::class)->intact($request));
        $this->assertSame(['value' => 'Ana Lima', 'label' => 'Full name', 'fact' => null], array_replace(['value' => 0], (new AnswerSheet($request))->data()['name']));
    }

    /** 1.151.0 (Portify plan tools-around-a-document-2026-12-29, 06c). */
    public function test_the_last_one_may_sign_a_printed_copy_and_that_paper_is_the_finished_document(): void
    {
        $request = $this->draft();
        [$ana, $sam, $office] = $request->participants()->get()->all();
        $this->flow()->prefill($request, ['fee' => '4500.00']);
        $this->flow()->send($request);
        $paper = '%PDF-signed-by-hand';
        $take = fn (FillableParticipant $who, string $sha) => $this->flow()->onPaper($who, $this->app->make(FillableFiles::class)->put($paper, 'x.pdf'), $sha, ['By email from sam@example.test, looked at by Rita'], ['actor' => 'Rita', 'ip' => '198.51.100.7']);
        $this->refused('Sam Okafor has not signed yet', fn () => $take($ana, hash('sha256', $paper)));
        $this->refused('not your turn', fn () => $take($sam, hash('sha256', $paper)));
        $this->flow()->answer($ana, ['no' => true, 'name' => 'Ana Lima', 'sign' => ['typed' => 'Ana Lima']]);

        $answer = fn (string $pdf) => new Response(200, [], json_encode(['pdf' => base64_encode($pdf), 'sha256' => hash('sha256', $pdf)]));
        $stack = HandlerStack::create(new MockHandler([$answer('%PDF-to-print'), $answer('%PDF-to-print'), $answer('%PDF-sealed')]));
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(AiClient::class, new AiClient('http://127.0.0.1:8007', 'k', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/'])));
        app(PaperCopy::class)->toPrint($sam->fresh());
        $this->assertStringNotContainsString('Ana Lima', (string) $this->sent[0]['request']->getBody(), 'she is still at work');
        $this->flow()->finish($ana, 'I agree');
        $this->assertSame('%PDF-to-print', app(PaperCopy::class)->toPrint($sam->fresh()));
        $this->assertStringContainsString('Ana Lima', (string) $this->sent[1]['request']->getBody());
        $this->assertStringContainsString('4500.00', (string) $this->sent[1]['request']->getBody());

        $this->refused('already finished', fn () => $take($ana, hash('sha256', $paper)));
        $this->assertSame(FillableRequest::SEALING, $take($sam, hash('sha256', $paper))->status);
        $this->app->call([new SealFillableRequestJob((string) $request->id), 'handle']);
        $this->assertSame([FillableRequest::COMPLETED, '%PDF-sealed'], [$request->refresh()->status, $this->kept[$request->result_ref]]);
        $body = (string) $this->sent[2]['request']->getBody();
        foreach ([$paper, 'Signed on paper, taken', hash('sha256', $paper), 'looked at by Rita'] as $said) {
            $this->assertStringContainsString($said, $body);
        }
        $this->assertStringNotContainsString('"id":"fee"', $body, 'the paper carries every answer already');
        $this->assertStringNotContainsString('198.51.100.7', $body, 'that is whoever looked at it');
        $this->assertTrue(app(Trail::class)->intact($request));
    }

    public function test_another_file_than_the_paper_that_came_is_never_made_the_finished_document(): void
    {
        $request = $this->draft();
        [$ana, $sam] = $request->participants()->get()->all();
        $this->flow()->prefill($request, ['fee' => '1']);
        $this->flow()->send($request);
        $this->flow()->answer($ana, ['no' => true, 'name' => 'Ana', 'sign' => ['typed' => 'Ana']]);
        $this->flow()->finish($ana, 'I agree');
        $this->flow()->onPaper($sam, $this->app->make(FillableFiles::class)->put('%PDF-other', 'x.pdf'), hash('sha256', '%PDF-came'), []);
        $this->app->instance(AiClient::class, new AiClient('http://127.0.0.1:8007', 'k', 60, new Guzzle(['handler' => HandlerStack::create(new MockHandler([]))])));
        $this->fails('is not the one that came', fn () => $this->app->call([new SealFillableRequestJob((string) $request->id), 'handle']));
        $this->assertSame(FillableRequest::SEALING, $request->refresh()->status);
    }

    private function fails(string $said, Closure $do): void
    {
        try {
            $do();
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($said, $e->getMessage());

            return;
        }
        $this->fail("Expected a failure saying: {$said}");
    }

    public function test_a_finished_document_is_sealed_when_the_product_wants_it_and_never_held_back_by_it(): void
    {
        $this->app->bind(DigitalSeal::class, fn ($app) => new class($app->make(AiClient::class)) extends DigitalSeal
        {
            protected function wanted(): bool
            {
                return true;
            }
        });
        $answer = fn (string $pdf) => new Response(200, [], json_encode(['pdf' => base64_encode($pdf), 'sha256' => hash('sha256', $pdf)]));
        foreach ([
            [DigitalSeal::SEALED, $answer('%PDF-with-seal'), '%PDF-with-seal'],
            [DigitalSeal::NO_CERTIFICATE, new Response(409, [], '{"error":"no_certificate","message":"None."}'), '%PDF-filled'],
            [DigitalSeal::FAILED, new Response(503, [], '{"error":"worker_unavailable","message":"Not now."}'), '%PDF-filled'],
        ] as [$became, $said, $kept]) {
            $request = $this->draft(FillableRequest::TOGETHER);
            $request->update(['status' => FillableRequest::SEALING]);
            $this->app->instance(AiClient::class, new AiClient('http://127.0.0.1:8007', 'k', 60, new Guzzle(['handler' => HandlerStack::create(new MockHandler([$answer('%PDF-filled'), $said])), 'base_uri' => 'http://127.0.0.1:8007/'])));
            $this->app->call([new SealFillableRequestJob((string) $request->id), 'handle']);
            $request->refresh();
            $this->assertSame([FillableRequest::COMPLETED, hash('sha256', $kept), $kept, $became],
                [$request->status, $request->result_sha256, $this->kept[$request->result_ref], DigitalSeal::on($request)]);
        }
    }

    public function test_together_everybody_is_invited_and_one_refusal_ends_it(): void
    {
        $request = $this->draft(FillableRequest::TOGETHER);
        $this->flow()->prefill($request, ['fee' => '10']);
        $this->flow()->send($request);
        [$ana, $sam] = $request->participants()->get()->all();
        $this->flow()->decline($sam, 'The fee is wrong');
        $this->assertSame(['invite Ana Lima', 'invite Sam Okafor', 'declined'], $this->told);
        $this->assertSame('The fee is wrong', $request->refresh()->end_reason);
        $this->refused('Somebody declined', fn () => $this->flow()->answer($ana, ['name' => 'Ana']));
    }

    public function test_past_its_last_day_nobody_can_act_and_it_ends_once(): void
    {
        $request = $this->draft(FillableRequest::TOGETHER, ['expires_at' => now()->addDay()]);
        $this->flow()->prefill($request, ['fee' => '10']);
        $this->flow()->send($request);
        $this->travel(2)->days();
        $this->refused('has passed', fn () => $this->flow()->answer($request->participants()->first(), ['name' => 'Ana']));
        $this->assertSame([1, 0], [$this->flow()->expireDue(), $this->flow()->expireDue()]);
        $this->assertSame(FillableRequest::EXPIRED, $request->refresh()->status);
    }

    public function test_a_wrong_address_is_put_right_and_nobody_else_signs_again(): void
    {
        $request = $this->draft(FillableRequest::TOGETHER);
        $this->flow()->prefill($request, ['fee' => '10']);
        $this->flow()->send($request);
        [$ana, $sam] = $request->participants()->get()->all();
        $this->flow()->answer($sam, ['csign' => ['typed' => 'Sam Okafor']]);
        $this->flow()->finish($sam, 'I agree');
        $this->flow()->opened($ana); // whoever reads the wrong address
        $this->flow()->answer($ana, ['name' => 'Somebody Else']);
        $this->told = [];

        foreach (['not a valid' => 'ana', 'already has that' => ' ANA@example.test '] as $said => $email) {
            $this->refused($said, fn () => $this->flow()->readdress($ana, $email));
        }
        $this->refused('already answered', fn () => $this->flow()->readdress($sam, 'sam@example.test'));
        $this->assertSame([], $this->told);

        $this->flow()->readdress($ana, 'ana.lima@example.test', ['actor' => 'Sam Okafor']);
        $ana->refresh();
        $this->assertSame(['ana.lima@example.test', null, FillableParticipant::INVITED], [$ana->email, $ana->opened_at, $ana->status]);
        $this->assertSame(['invite Ana Lima'], $this->told);
        $this->assertNull($request->answers()->where('blank_id', 'name')->first(), 'What a stranger typed is not hers.');
        $this->assertSame(FillableParticipant::DONE, $sam->refresh()->status);
        $this->assertTrue(app(Trail::class)->intact($request));
        $this->assertTrue(FillableRequests::answersUnchanged($request));
    }

    public function test_somebody_whose_turn_has_not_come_is_readdressed_quietly_and_an_account_cannot_be(): void
    {
        $request = $this->draft();
        $this->flow()->prefill($request, ['fee' => '10']);
        $this->flow()->send($request);
        $sam = $request->participants()->where('role_key', 'consultant')->first();
        $this->told = [];
        $this->flow()->readdress($sam, 'sam@example.test');
        $this->assertSame([[], FillableParticipant::WAITING], [$this->told, $sam->refresh()->status]);
        $sam->update(['person_ref' => 'user:7']);
        $this->refused('own account', fn () => $this->flow()->readdress($sam, 'other@example.test'));
    }

    public function test_more_time_opens_an_ended_document_again_and_keeps_who_signed(): void
    {
        $request = $this->draft(FillableRequest::TOGETHER, ['expires_at' => now()->addDay()]);
        $this->flow()->prefill($request, ['fee' => '10']);
        $this->flow()->send($request);
        [$ana, $sam] = $request->participants()->get()->all();
        $this->flow()->answer($sam, ['csign' => ['typed' => 'Sam Okafor']]);
        $this->flow()->finish($sam, 'I agree');
        $this->flow()->moreTime($request, now()->addDays(2));
        $this->assertNotContains('expired', $this->told);
        $this->travel(3)->days();
        $this->flow()->expireDue();
        $this->told = [];

        $this->refused('after today', fn () => $this->flow()->moreTime($request, now()->subHour()));
        $this->flow()->moreTime($request, now()->addWeek());
        $request->refresh();
        $this->assertSame([FillableRequest::SENT, null], [$request->status, $request->ended_at]);
        $this->assertSame(['invite Ana Lima'], $this->told, 'Only who has not signed is asked again.');
        $this->flow()->answer($ana, ['name' => 'Ana Lima']);
        $this->flow()->cancel($request, 'No longer needed');
        $this->refused('was cancelled', fn () => $this->flow()->moreTime($request, now()->addWeek()));
    }

    public function test_an_approver_needs_no_blank_and_the_people_must_match_the_document(): void
    {
        $version = $this->version();
        $client = ['name' => 'Ana', 'role' => 'client'];
        $sam = ['name' => 'Sam', 'role' => 'consultant'];
        $draft = fn (array ...$people) => $this->flow()->draft($version, 'c:1', 'T', $people);
        $this->refused('Say who "Consultant" is.', fn () => $draft($client));
        $this->refused('Only one person can be "Client".', fn () => $draft($client, $client, $sam));
        $this->refused('nothing in this document for Bo', fn () => $draft($client, $sam, ['name' => 'Bo', 'role' => 'witness']));

        $request = $draft(['name' => 'Bo', 'does' => 'approve'], $client, $sam);
        $this->flow()->prefill($request, ['fee' => '10']);
        $this->flow()->send($request);
        $bo = $request->participants()->first();
        $this->refused('not yours', fn () => $this->flow()->answer($bo, ['name' => 'x']));
        $this->assertSame(FillableRequest::SENT, $this->flow()->finish($bo, 'Looks right')->status);
        $this->assertSame('approved', $request->events()->get()->last()->kind);
    }

    public function test_a_value_must_suit_its_blank(): void
    {
        $fault = fn (string $type, mixed $value) => AnswerSheet::fault(['type' => $type, 'label' => 'It', 'options' => ['A']], $value) !== null;
        foreach ([['date', '2026-02-30'], ['date', 'tomorrow'], ['number', 'ten'], ['checkbox', 'yes'], ['choice', 'B'], ['text', 5],
            ['signature', 'Ana'], ['signature', ['image' => base64_encode('<svg>')]], ['signature', ['typed' => ' ']], ['file', 'a.pdf']] as [$type, $value]) {
            $this->assertTrue($fault($type, $value), $type.' '.json_encode($value));
        }
        foreach ([['date', '2028-02-29'], ['number', '-4.5'], ['checkbox', false], ['choice', 'A'], ['text', ''], ['signature', ['image' => base64_encode("\x89PNG...")]]] as [$type, $value]) {
            $this->assertFalse($fault($type, $value), $type.' '.json_encode($value));
        }
    }
}
