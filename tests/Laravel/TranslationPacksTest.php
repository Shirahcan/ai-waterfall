<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\TranslationPacks\JoinTranslationPackJob;
use Shirahcan\AiClient\Laravel\TranslationPacks\PackDoor;
use Shirahcan\AiClient\Laravel\TranslationPacks\PackFiles;
use Shirahcan\AiClient\Laravel\TranslationPacks\PrepareTranslationPackJob;
use Shirahcan\AiClient\Laravel\TranslationPacks\TranslationPack;
use Shirahcan\AiClient\Laravel\TranslationPacks\TranslationPackAnswers;
use Shirahcan\AiClient\Laravel\TranslationPacks\TranslationPackHost;
use Shirahcan\AiClient\Laravel\TranslationPacks\TranslationPackRoutes;
use Shirahcan\AiClient\Laravel\TranslationPacks\TranslationPacks;
use Shirahcan\AiClient\Laravel\TranslationPacks\TranslationPackSender;
use Shirahcan\AiClient\Laravel\TranslationPacks\TranslationRule;

/** 1.127.0: a document given to a human translator, by link and code, and what comes back. */
class TranslationPacksTest extends TestCase
{
    public const RULE = [
        'authority' => 'The ministry', 'country' => 'Canada', 'source_url' => 'https://ministry.example.test/rule', 'read_on' => '2026-12-26',
        'languages' => ['en', 'fr'], 'barred' => [['key' => 'applicant', 'label' => 'the applicant'], ['key' => 'representative', 'label' => 'their representative']],
        'affidavit' => ['certified_here' => 'not_needed', 'certified_elsewhere' => 'required', 'not_certified' => 'required'],
        'certified_means' => 'A member in good standing.', 'affidavit_means' => 'Sworn before a commissioner.', 'notes' => ['Translate every stamp.'],
        'declaration' => ['I translated "{document}" from {from} to {to}.'],
    ];

    public static ?array $rule;

    public static bool $mayAsk;

    /** @var list<array{string, array<string, string>}> */
    public static array $told = [];

    /** @var list<string> */
    public static array $used = [];

    private MockHandler $service;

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
        Queue::fake();
        Storage::fake('local');
        [self::$rule, self::$mayAsk, self::$told, self::$used] = [self::RULE, true, [], []];
        $this->service = new MockHandler;
        $this->app->instance(AiClient::class, new AiClient('https://ai.example.test', 'key', http: new Guzzle(['handler' => HandlerStack::create($this->service)])));
        $this->app->bind(TranslationPackHost::class, AMinistry::class);
        TranslationPackRoutes::mount('papers/{paper}/translation', [PaperTranslationController::class, 'translation']);
        TranslationPackRoutes::mountDoor('translate-for/{token}');
    }

    private static function pdf(string $is = 'x'): Response
    {
        return new Response(200, [], (string) json_encode(['pdf' => base64_encode("%PDF-$is"), 'sha256' => hash('sha256', "%PDF-$is")]));
    }

    private static function statement(): Response
    {
        $blank = fn (string $id, string $type, int $y) => ['id' => $id, 'page' => 0, 'rect' => [60, $y, 300, $y + 16], 'type' => $type, 'label' => ucfirst($id), 'role' => 'translator', 'required' => true];

        return new Response(200, [], (string) json_encode(['pdf' => base64_encode('%PDF-s'), 'sha256' => hash('sha256', '%PDF-s'), 'pages' => [['width' => 612, 'height' => 792]],
            'blanks' => [$blank('name', 'text', 100), $blank('member_number', 'text', 130), $blank('signature', 'signature', 160), $blank('signed_on', 'date', 200)]]));
    }

    /** @param  array<string, mixed>  $with */
    private function ask(array $with = []): \Illuminate\Testing\TestResponse
    {
        $this->service->append(self::pdf('pages'));

        return $this->postJson('papers/p1/translation', $with + ['name' => 'Rosa Diaz', 'email' => 'rosa@example.test', 'to' => 'en', 'not_barred' => true]);
    }

    /** Asked, prepared with no draft, and let in with the code. */
    private function atWork(): array
    {
        $this->ask()->assertOk();
        $pack = TranslationPack::query()->sole();
        app(TranslationPacks::class)->prepared($pack, null);
        $door = 'translate-for/'.$pack->refresh()->token;
        $this->postJson("$door/code")->assertOk();
        $visit = $this->postJson("$door/enter", ['code' => last(self::$told)[1]['code']])->assertOk()->json('data.visit');

        return [$pack, $door, [PackDoor::VISIT_HEADER => $visit]];
    }

    private function finished(): TranslationPack
    {
        [$pack, $door, $as] = $this->atWork();
        $this->service->append(self::statement(), self::pdf('checked'));
        $this->postJson("$door/standing", ['standing' => 'certified_here', 'independent' => true], $as)->assertOk();
        $this->post("$door/files/translation", ['file' => UploadedFile::fake()->createWithContent('mine.pdf', '%PDF-mine')], $as)->assertOk();
        $this->putJson("$door/answers", ['answers' => ['member_number' => 'C-4471', 'signature' => ['typed' => 'Rosa Diaz'], 'signed_on' => '2026-12-26']], $as)->assertOk();
        $this->postJson("$door/finish", ['agreed_to' => 'I sign on screen.'], $as)->assertOk()->assertJsonPath('data.status', 'joining');
        Queue::assertPushed(JoinTranslationPackJob::class);
        $this->service->append(self::pdf('declared'), self::pdf('whole'));
        $this->app->call([new JoinTranslationPackJob((string) $pack->id), 'handle']);

        return $pack->refresh();
    }

    public function test_a_rule_says_everything_it_lacks_and_without_one_nothing_is_sent(): void
    {
        $this->assertSame(['authority', 'country', 'certified_means', 'affidavit_means', 'source_url', 'read_on', 'languages', 'declaration', 'barred', 'affidavit'],
            array_keys(TranslationRule::problems([])));
        $this->assertSame(['read_on'], array_keys(TranslationRule::problems(['read_on' => '2026-02-30'] + self::RULE)));

        self::$rule = null;
        $this->getJson('papers/p1/translation')->assertOk()->assertJsonPath('data.rule', null)->assertJsonPath('data.pack', null);
        $this->postJson('papers/p1/translation', ['name' => 'R', 'email' => 'r@example.test', 'to' => 'en', 'not_barred' => true])
            ->assertStatus(422)->assertJsonPath('message', 'The rule for who may translate has not been set up yet, so nothing can be sent. An admin can set it.');
    }

    public function test_nobody_the_rule_bars_can_be_asked(): void
    {
        $this->postJson('papers/p1/translation', ['name' => 'Ana', 'email' => ' ANA@example.test ', 'to' => 'en', 'not_barred' => true])->assertStatus(422);
        $said = $this->postJson('papers/p1/translation', ['name' => 'Ana', 'email' => 'ANA@example.test', 'to' => 'en', 'not_barred' => true])->assertStatus(422);
        $this->assertStringContainsString('the applicant, who may not translate it', $said->json('message'));
        $this->postJson('papers/p1/translation', ['name' => 'R', 'email' => 'r@example.test', 'to' => 'en', 'not_barred' => false])->assertStatus(422);
        $this->postJson('papers/p1/translation', ['name' => 'R', 'email' => 'r@example.test', 'to' => 'es', 'not_barred' => true])->assertStatus(422)
            ->assertJsonPath('message', 'It can be translated into English or French.');
        self::$mayAsk = false;
        $this->ask()->assertStatus(403);
        $this->assertSame(0, TranslationPack::query()->count());
    }

    public function test_asking_keeps_the_file_encrypted_and_one_translator_at_a_time(): void
    {
        $this->ask()->assertOk()->assertJsonPath('data.pack.status', 'preparing')->assertJsonPath('data.pack.from', 'Spanish');
        Queue::assertPushed(PrepareTranslationPackJob::class);
        $row = (string) json_encode(DB::table('ai_translation_packs')->first());
        foreach (['Rosa', 'rosa@', 'Birth certificate', 'original'] as $word) {
            $this->assertStringNotContainsString($word, $row);
        }
        foreach (Storage::disk('local')->allFiles() as $file) {
            $this->assertStringNotContainsString('%PDF', Storage::disk('local')->get($file));
        }
        $this->ask(['email' => 'other@example.test'])->assertStatus(422)->assertJsonPath('message', 'Rosa Diaz already has this document.');
    }

    public function test_the_draft_goes_along_in_word_and_no_draft_stops_nobody(): void
    {
        $this->ask()->assertOk();
        $pack = TranslationPack::query()->sole();
        $this->service->append(new Response(202, [], '{"id":"t1","status":"ready"}'), new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-draft'),
            new Response(200, [], (string) json_encode(['docx' => base64_encode('PK-word')])));
        $this->app->call([new PrepareTranslationPackJob((string) $pack->id), 'handle']);
        $this->assertSame(['waiting', 'ready', 'DRAFT to correct - Birth certificate.docx'], [$pack->refresh()->status, $pack->draft_state, $pack->file('draft')['name']]);
        $this->assertSame('PK-word', app(PackFiles::class)->read($pack->file('draft')));
        $this->assertSame('invite', self::$told[0][0]);

        DB::table('ai_translation_packs')->delete();
        $this->ask()->assertOk();
        $pack = TranslationPack::query()->sole();
        $this->service->append(new Response(422, [], '{"message":"There is no text to translate."}'));
        $this->app->call([new PrepareTranslationPackJob((string) $pack->id), 'handle']);
        $this->assertSame(['waiting', 'none'], [$pack->refresh()->status, $pack->draft_state]);
        $this->assertCount(2, self::$told);
    }

    public function test_the_link_alone_shows_nothing_of_the_document(): void
    {
        [$pack, $door, $as] = $this->atWork();
        $locked = $this->getJson($door)->assertOk()->assertJsonPath('data.open', false)->assertJsonPath('data.sent_to', 'ro***@example.test');
        $this->assertStringNotContainsString('Birth', (string) $locked->getContent());
        $this->get("$door/files/original")->assertStatus(401);
        $this->getJson($door, $as)->assertOk()->assertJsonPath('data.title', 'Birth certificate')->assertJsonPath('data.missing.standing', 'Say what kind of translator you are.');
        $this->assertSame('%PDF-original', $this->get("$door/files/original", $as)->assertOk()->getContent());
        $this->get("$door/files/result", $as)->assertStatus(404);
        $this->postJson('translate-for/nothing/code')->assertStatus(404);

        $this->postJson("$door/code")->assertStatus(429);
        $this->travel(2)->minutes();
        $this->postJson("$door/code")->assertOk();
        foreach (range(1, PackDoor::TRIES) as $_) {
            $this->postJson("$door/enter", ['code' => '000000'])->assertStatus(422);
        }
        $this->postJson("$door/enter", ['code' => last(self::$told)[1]['code']])->assertStatus(423);
        app(TranslationPacks::class)->cancel($pack);
        $this->getJson($door, $as)->assertStatus(410)->assertJsonPath('message', 'This translation is no longer needed.');
    }

    public function test_a_translator_the_rule_bars_ends_it_and_the_sender_is_told(): void
    {
        [$pack, $door, $as] = $this->atWork();
        $this->postJson("$door/standing", ['standing' => 'certified_here', 'independent' => false], $as)->assertOk()->assertJsonPath('data.status', 'declined');
        $this->assertSame('declined', last(self::$told)[0]);
        $this->postJson("$door/finish", ['agreed_to' => 'yes'], $as)->assertStatus(422);
        $this->assertNotNull($pack->refresh()->ended_at);
    }

    public function test_nothing_finishes_without_their_own_file_and_the_affidavit_the_rule_asks_for(): void
    {
        [, $door, $as] = $this->atWork();
        $this->service->append(self::statement(), self::pdf('checked'), self::pdf('checked'));
        $this->postJson("$door/standing", ['standing' => 'not_certified', 'independent' => true], $as)->assertOk()
            ->assertJsonPath('data.needs_affidavit', true)->assertJsonPath('data.statement.paragraphs.0', 'I translated "Birth certificate" from Spanish to English.')
            ->assertJsonPath('data.answers.name', 'Rosa Diaz');
        $this->post("$door/files/translation", ['file' => UploadedFile::fake()->createWithContent('t.docx', "PK\x03\x04")], $as + ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', 'Send the translation as a PDF or a photo, with your stamp and signature on it. A Word file has neither.');
        $this->putJson("$door/answers", ['answers' => ['member_number' => '1', 'signature' => ['typed' => 'R'], 'signed_on' => '2026-12-26']], $as)->assertOk();
        $this->postJson("$door/finish", ['agreed_to' => 'yes'], $as)->assertStatus(422)->assertJsonPath('missing.affidavit', 'Add your affidavit.')
            ->assertJsonPath('missing.translation', 'Add your translation.');
        // A new file takes the signature off: it was given before that file was there.
        $this->post("$door/files/translation", ['file' => UploadedFile::fake()->createWithContent('t.pdf', '%PDF-t')], $as)->assertOk()
            ->assertJsonMissingPath('data.answers.signature')->assertJsonPath('data.answers.member_number', '1');
    }

    public function test_a_document_whose_language_nobody_said_is_named_by_the_translator(): void
    {
        foreach (['es' => false, null => true] as $from => $isAsked) {
            [$pack, $door, $as] = $this->atWork();
            $pack->update(['from_language' => $from === '' ? null : $from]);
            $this->service->append(self::statement());
            $this->postJson("$door/standing", ['standing' => 'certified_here', 'independent' => true], $as)->assertOk();
            $asked = json_decode((string) $this->service->getLastRequest()->getBody(), true);
            $labels = array_column($asked['fields'], 'label', 'id');
            $this->assertSame($isAsked, isset($labels['from_language']));
            $this->assertSame($isAsked ? 'I am fluent in the language of the document and English.' : 'I am fluent in Spanish and English.', $labels['fluent']);
            $this->assertStringNotContainsString('{from}', implode(' ', $asked['paragraphs']));
            $pack->delete();
        }
    }

    public function test_what_comes_back_is_one_file_and_accepting_puts_it_to_use_once(): void
    {
        $pack = $this->finished();
        $this->assertSame('returned', $pack->status);
        $sent = (string) $this->service->getLastRequest()->getBody();
        $order = array_map(fn ($part) => strpos($sent, $part), ['%PDF-mine', '%PDF-declared', '%PDF-pages']);
        $this->assertSame($order, collect($order)->sort()->values()->all(), 'the translation, the declaration, the original');
        $this->getJson('papers/p1/translation')->assertJsonPath('data.pack.member_number', 'C-4471')->assertJsonPath('data.pack.files.result', 'Birth certificate - translation.pdf');

        $this->postJson('papers/p1/translation/accept')->assertOk()->assertJsonPath('data.pack.status', 'accepted');
        $this->postJson('papers/p1/translation/accept')->assertStatus(422);
        $this->assertSame(['%PDF-whole'], self::$used);
        $this->travel(400)->days();
        $this->artisan('ai:translation-packs-purge')->assertSuccessful();
        $this->assertSame('%PDF-mine', app(PackFiles::class)->read($pack->refresh()->file('translation')), 'the proof is kept with the document');
    }

    public function test_asking_for_changes_takes_the_signature_off_and_says_what(): void
    {
        $pack = $this->finished();
        $this->postJson('papers/p1/translation/again', ['note' => 'The stamp on page 2 is missing.'])->assertOk()->assertJsonPath('data.pack.status', 'waiting');
        $this->assertSame(['again', 'The stamp on page 2 is missing.'], [last(self::$told)[0], last(self::$told)[1]['note']]);
        $this->assertSame(['name', 'member_number'], array_keys($pack->refresh()->answers));
        $this->assertNull($pack->file('result'));
        $this->assertNotNull($pack->file('translation'));
    }

    public function test_what_came_to_nothing_loses_its_files(): void
    {
        $this->ask()->assertOk();
        $pack = TranslationPack::query()->sole();
        app(TranslationPacks::class)->prepared($pack, null);
        $this->travel(61)->days();
        $this->assertSame(1, app(TranslationPacks::class)->purge(30));
        $this->assertSame(['cancelled', []], [$pack->refresh()->status, $pack->files]);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}

class AMinistry implements TranslationPackHost
{
    public function rule(string $subjectRef): ?array
    {
        return TranslationPacksTest::$rule;
    }

    public function url(string $token): string
    {
        return "https://product.example.test/translate-for/$token";
    }

    public function askedBy(TranslationPack $pack): string
    {
        return 'Sam Okafor, Northgate';
    }

    public function tell(string $what, TranslationPack $pack, array $with = []): void
    {
        TranslationPacksTest::$told[] = [$what, $with];
    }
}

class PaperTranslationController
{
    public function translation(Request $request, string $paper, TranslationPackAnswers $answers)
    {
        return $answers->to($request, new TranslationPackSender('case:1', $paper, 'user:1', TranslationPacksTest::$mayAsk,
            fn () => ['bytes' => '%PDF-original', 'name' => 'acta.pdf', 'mime' => 'application/pdf', 'from' => 'es', 'title' => 'Birth certificate'],
            fn () => [['email' => 'ana@example.test', 'who' => 'the applicant'], ['email' => null, 'who' => 'a partner']],
            function (string $pdf) {
                TranslationPacksTest::$used[] = $pdf;
            }));
    }
}
