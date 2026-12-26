<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\DocumentWords;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DocumentLanguageSource;
use Shirahcan\AiClient\Laravel\DocumentSearch\DocumentSearch;
use Shirahcan\AiClient\Laravel\DocumentSearch\DocumentSearchAnswers;
use Shirahcan\AiClient\Laravel\DocumentSearch\DocumentTexts;
use Shirahcan\AiClient\Laravel\DocumentSearch\ReadDocumentWordsJob;
use Shirahcan\AiClient\Laravel\DocumentSearch\WordFinder;

/** Searching inside a product's documents: only the ones named, encrypted, read once, and honest about what was not read. */
class DocumentSearchTest extends TestCase
{
    private const LETTER = "Letter of employment\nEmployer's name: Maple Bakery Ltd.\nAddress: 14 Queen Street, Montréal\nPhone: (613) 555 0142";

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
        $app['config']->set('ai-client.document_search.queue', 'documents');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        Queue::fake();
        $this->app->instance(DocumentLanguageSource::class, new class implements DocumentLanguageSource
        {
            public function bytes(string $ref): ?array
            {
                return $ref === 'gone' ? null : ['bytes' => '%PDF-'.$ref, 'name' => $ref.'.pdf'];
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

    private function texts(): DocumentTexts
    {
        return $this->app->make(DocumentTexts::class);
    }

    private function find(array $files, string $typed): array
    {
        return $this->app->make(DocumentSearch::class)->find($files, $typed);
    }

    /** @param  list<string|array{string, string}>  $pages  a page's words, or the words and how they were read */
    private function keep(string $ref, array $pages, int $total = 0): void
    {
        $this->texts()->keep($ref, (string) $this->texts()->begin($ref), DocumentWords::fromAnswer(['id' => 'w', 'status' => 'ready', 'metadata' => ['total' => $total],
            'pages' => array_map(fn ($i, $p) => ['page' => $i + 1, 'text' => is_array($p) ? $p[0] : $p, 'read' => is_array($p) ? $p[1] : 'file'], array_keys($pages), $pages)]));
    }

    private function answers(array ...$bodies): void
    {
        $stack = HandlerStack::create(new MockHandler(array_map(fn ($b) => new Response(200, ['Content-Type' => 'application/json'], json_encode($b)), $bodies)));
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(AiClient::class, new AiClient('http://127.0.0.1:8007', 'k', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/'])));
    }

    /** Runs what was queued, one after the other, until nothing more is. */
    private function work(): void
    {
        for ($done = 0; ($job = Queue::pushed(ReadDocumentWordsJob::class)->get($done)) !== null; $done++) {
            $this->app->call([$job, 'handle']);
        }
    }

    public function test_it_names_the_document_and_the_page_and_shows_the_words(): void
    {
        $this->keep('a', ['A bank statement for December.']);
        $this->keep('b', ['Cover page', self::LETTER]);

        $found = $this->find(['a' => 'Statement.pdf', 'b' => 'Letter.pdf'], "the employer's address");

        $this->assertSame([['b', 'Letter.pdf', 2]], array_map(fn ($r) => [$r['ref'], $r['name'], $r['pages'][0]['page']], $found['results']));
        $page = $found['results'][0]['pages'][0];
        $this->assertSame(['Employer', 'Address'], $page['words']);
        $said = implode('', array_column($page['pieces'], 'text'));
        $this->assertSame((string) preg_replace('/\s+/', ' ', self::LETTER), $said);
        $this->assertSame(['Employer', 'Address'], array_values(array_column(array_filter($page['pieces'], fn ($p) => $p['hit']), 'text')));
        $this->assertSame([false, [], [], 2, true], [$found['partly'], $found['reading'], $found['unread'], $found['files'], $found['asked']]);
        Queue::assertNothingPushed();
    }

    public function test_only_the_files_named_are_ever_looked_at_or_mentioned(): void
    {
        $this->keep('mine', ['Nothing here.']);
        $this->keep('theirs', [self::LETTER]);
        $this->texts()->begin('theirs-too');

        $found = $this->find(['mine' => 'Mine.pdf'], 'Maple Bakery');

        $this->assertSame([[], [], [], 1], [$found['results'], $found['reading'], $found['unread'], $found['files']]);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function typed(): iterable
    {
        yield 'capitals and an accent' => ['MONTREAL', true];
        yield 'an accent the page lacks' => ['quéen', true];
        yield 'a plural' => ['addresses', true];
        yield 'the start of a word' => ['employ', true];
        yield 'the middle of a word' => ['ployer', false];
        yield 'a phone number, spaced another way' => ['613-555-0142', true];
        yield 'a phone number, not spaced' => ['6135550142', true];
        yield 'another phone number' => ['613-555-0143', false];
        yield 'a short number is not the start of a longer one' => ['1', false];
        yield 'words that stand together' => ['"queen street"', true];
        yield 'words that do not' => ['"maple street"', false];
        yield 'a question' => ['Which document has the employer address?', true];
        yield 'only small words' => ['of', true];
    }

    #[DataProvider('typed')]
    public function test_what_was_typed_need_not_be_how_it_is_written(string $typed, bool $there): void
    {
        $this->assertSame($there, (WordFinder::for($typed)->on(self::LETTER)['found'] ?? 0) === WordFinder::for($typed)->size());
    }

    public function test_other_ways_of_writing(): void
    {
        $this->assertSame(['U 123 456 789'], WordFinder::for('U123456789')->on("Permit U 123 456 789\nIssued 2026")['words']);
        $this->assertSame(['U123456789'], WordFinder::for('u-1234-56789')->on('Permit U123456789')['words']);
        $this->assertNull(WordFinder::for('1990')->on('Reference 199055'));
        $this->assertSame(['東京'], WordFinder::for('東京')->on('住所: 東京都千代田区')['words']);
        $this->assertNull(WordFinder::for('京東')->on('住所: 東京都千代田区'));
        $this->assertSame(['Адрес'], WordFinder::for('адрес')->on('Адрес работодателя')['words']);
        $this->assertNull(WordFinder::for(' ?! '));
    }

    public function test_a_long_page_shows_only_what_stands_around_it(): void
    {
        $long = str_repeat('Ordinary words of a long contract. ', 60);
        $pieces = WordFinder::for('indemnity')->on($long.'The indemnity is capped. '.$long)['pieces'];

        $said = implode('', array_column($pieces, 'text'));
        $this->assertStringStartsWith('… ', $said);
        $this->assertStringEndsWith(' …', $said);
        $this->assertLessThan(260, strlen($said));
        $this->assertStringContainsString('The indemnity is capped', $said);

        // Far apart on the page: the rarer of the two is shown, never everything between them.
        $said = implode('', array_column(WordFinder::for('contract indemnity')->on($long.$long.'indemnity')['pieces'], 'text'));
        $this->assertLessThan(260, strlen($said));
    }

    public function test_a_page_with_all_of_it_hides_the_rest_and_some_of_it_is_said_to_be_some(): void
    {
        $this->keep('a', ['The employer signed.']);
        $this->keep('b', [self::LETTER]);
        $this->keep('c', ['Address of the bank']);

        $this->assertSame(['b'], array_column($this->find(['a' => 'A', 'b' => 'B', 'c' => 'C'], 'employer address')['results'], 'ref'));
        $some = $this->find(['a' => 'A', 'c' => 'C'], 'employer address');
        $this->assertSame([true, ['a', 'c']], [$some['partly'], array_column($some['results'], 'ref')]);
        $this->assertSame([], $this->find(['a' => 'A'], 'employer salary overtime')['results'], 'one word of three answers nothing');
    }

    public function test_a_document_is_found_by_its_name_and_comes_first(): void
    {
        $this->keep('a', ['The passport is attached.']);
        $this->keep('b', ['P<UTO']);

        $found = $this->find(['a' => 'Letter.pdf', 'b' => 'Passport_Ana.pdf'], 'passport')['results'];

        $this->assertSame([['b', true, []], ['a', false]], [[$found[0]['ref'], $found[0]['named'], $found[0]['pages']], [$found[1]['ref'], $found[1]['named']]]);
    }

    public function test_a_first_search_has_the_files_read_once_and_then_finds_them(): void
    {
        $files = ['a' => 'A.pdf', 'b' => 'B.pdf'];
        $this->assertSame(['a', 'b'], $this->find($files, 'bakery')['reading']);
        $this->find($files, 'something else');
        Queue::assertPushed(ReadDocumentWordsJob::class, 2);
        Queue::assertPushedOn('documents', ReadDocumentWordsJob::class);

        $page = ['page' => 1, 'text' => self::LETTER, 'read' => 'picture'];
        $this->answers(['id' => 'w1', 'status' => 'queued'], ['id' => 'w2', 'status' => 'ready', 'pages' => [], 'metadata' => ['total' => 0]],
            ['id' => 'w1', 'status' => 'ready', 'pages' => [$page], 'metadata' => ['total' => 1]]);
        $this->work();

        $found = $this->find($files, 'bakery');
        $this->assertSame([[], 'a', true], [$found['reading'], $found['results'][0]['ref'], $found['results'][0]['pages'][0]['picture']]);
        $this->assertSame(['POST', 'POST', 'GET'], array_map(fn ($s) => $s['request']->getMethod(), $this->sent));
        $this->assertStringEndsWith('documents/words/w1', (string) $this->sent[2]['request']->getUri());
        $this->assertStringNotContainsString('Bakery', (string) json_encode(DB::table(DocumentTexts::TABLE)->get()));
    }

    public function test_what_nobody_could_read_is_said_and_never_passed_off_as_not_found(): void
    {
        $this->keep('part', ['Some words', ['', 'unread']], 4);
        $this->texts()->fail('locked', (string) $this->texts()->begin('locked'), 'Locked.', forGood: true);
        $this->texts()->fail('gone', (string) $this->texts()->begin('gone'), 'No answer.');

        $this->assertSame([['ref' => 'part', 'name' => 'P', 'pages' => 3, 'file' => false], ['ref' => 'locked', 'name' => 'L', 'pages' => null, 'file' => true],
            ['ref' => 'gone', 'name' => 'G', 'pages' => null, 'file' => false]], $this->find(['part' => 'P', 'locked' => 'L', 'gone' => 'G'], 'bakery')['unread']);
        Queue::assertNothingPushed();

        $this->travel(DocumentTexts::AGAIN_AFTER_MINUTES + 1)->minutes();
        $this->assertSame(['part', 'gone'], $this->find(['part' => 'P', 'locked' => 'L', 'gone' => 'G'], 'bakery')['reading'], 'a locked file stays locked');
    }

    public function test_a_file_that_never_reads_is_not_tried_for_ever(): void
    {
        foreach (range(1, DocumentTexts::ATTEMPTS) as $time) {
            $this->texts()->fail('a', (string) $this->texts()->begin('a'), 'No.');
            $this->travel(DocumentTexts::AGAIN_AFTER_MINUTES + 1)->minutes();
        }
        $this->assertNull($this->texts()->begin('a'));
    }

    public function test_a_failed_second_look_keeps_the_words_of_the_first(): void
    {
        $this->keep('a', [self::LETTER, ['', 'unread']]);
        $this->travel(DocumentTexts::AGAIN_AFTER_MINUTES + 1)->minutes();
        $reading = (string) $this->texts()->begin('a');
        $this->assertSame('a', $this->find(['a' => 'A'], 'bakery')['results'][0]['ref'], 'searched while it is read again');

        $this->texts()->fail('a', $reading, 'No answer.');

        $this->assertSame([[], 1], [$this->find(['a' => 'A'], 'bakery')['reading'], $this->find(['a' => 'A'], 'bakery')['unread'][0]['pages']]);
    }

    public function test_a_file_deleted_or_replaced_while_it_is_read_leaves_nothing_behind(): void
    {
        $old = (string) $this->texts()->begin('a');
        $this->texts()->forget('a');
        $this->texts()->keep('a', $old, DocumentWords::fromAnswer(['id' => 'w', 'status' => 'ready', 'pages' => [['page' => 1, 'text' => 'old', 'read' => 'file']]]));
        $this->assertSame(0, DB::table(DocumentTexts::TABLE)->count());

        $this->texts()->begin('a');
        $this->answers();
        $this->app->call([new ReadDocumentWordsJob('a', $old), 'handle']);
        $this->assertSame([], $this->sent, 'the old reading stops before it sends anything');
    }

    public function test_a_file_that_cannot_be_fetched_or_a_service_that_is_down_is_kept_as_such(): void
    {
        $this->app->instance(AiClient::class, new AiClient('http://127.0.0.1:8007', 'k', 60, new Guzzle(['handler' => HandlerStack::create(new MockHandler([new Response(500), new Response(500), new Response(500)])), 'base_uri' => 'http://127.0.0.1:8007/'])));
        $this->find(['gone' => 'G', 'down' => 'D'], 'bakery');
        $this->work();

        $this->assertSame(['failed', 'failed'], array_column($this->texts()->standing(['gone', 'down']), 'status'));
    }

    public function test_while_ai_is_paused_nothing_is_paid_for_and_the_scan_is_read_later(): void
    {
        AiClient::pauseWhen(fn () => 'a test session');
        $this->find(['a' => 'A'], 'bakery');
        AiClient::pauseWhen(null);
        $this->answers(['id' => 'w', 'status' => 'ready', 'pages' => [['page' => 1, 'text' => '', 'read' => 'unread']], 'metadata' => ['total' => 1]]);
        $this->work();
        $this->assertMatchesRegularExpression('/name="ai"[\s\S]*?\r\n\r\n0\r\n/', (string) $this->sent[0]['request']->getBody());

        $this->find(['a' => 'A'], 'bakery');
        Queue::assertPushed(ReadDocumentWordsJob::class, 2);
    }

    public function test_the_words_of_a_copied_file_come_along(): void
    {
        $this->keep('a', [self::LETTER]);
        $this->texts()->copy('a', 'b');
        $this->assertSame('b', $this->find(['b' => 'B'], 'bakery')['results'][0]['ref']);
    }

    public function test_the_route_answers_and_asks_for_something_to_look_for(): void
    {
        $this->keep('a', [self::LETTER]);
        Route::post('search', fn (Request $request, DocumentSearchAnswers $answers) => $answers->to($request, ['a' => 'A']));

        $this->postJson('search', ['words' => 'bakery'])->assertOk()->assertJsonPath('data.results.0.ref', 'a');
        $this->postJson('search', ['words' => 'x'])->assertStatus(422)->assertJsonPath('errors.words.0', 'Type at least two letters.');
    }
}
