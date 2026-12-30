<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Orchestra\Testbench\TestCase;
use RuntimeException;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\Fillable\AnswerSheet;
use Shirahcan\AiClient\Laravel\Fillable\FillableFiles;
use Shirahcan\AiClient\Laravel\Fillable\FillableTemplates;
use Shirahcan\AiClient\Laravel\Fillable\Layout;
use Shirahcan\AiClient\Laravel\Fillable\LayoutProblem;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableTemplate;
use Shirahcan\AiClient\Laravel\Fillable\Pictures;

/** 1.153.0 (Portify plan pictures-on-documents-2026-12-30): logos set into the pages once, and a photo on each copy. */
class FillablePicturesTest extends TestCase
{
    private const PAGES = [['width' => 612, 'height' => 792], ['width' => 612, 'height' => 792]];

    private const BLANK = ['id' => 'b1', 'page' => 0, 'rect' => [60, 100, 260, 116], 'type' => 'text', 'label' => 'Full name', 'role' => 'client'];

    private const PHOTO = ['id' => 'face', 'page' => 0, 'rect' => [400, 60, 500, 180], 'type' => 'photo', 'label' => 'Photo', 'role' => 'client', 'required' => true, 'fit' => 'fill'];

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
        $this->app->instance(FillableFiles::class, new class($this) implements FillableFiles
        {
            public function __construct(private readonly FillablePicturesTest $test) {}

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
    }

    private function service(string ...$pdfs): void
    {
        $stack = HandlerStack::create(new MockHandler(array_map(fn (string $pdf) => new Response(200, [], json_encode(['pdf' => base64_encode($pdf), 'sha256' => hash('sha256', $pdf)])), $pdfs)));
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(AiClient::class, new AiClient('http://127.0.0.1:8007', 'k', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/'])));
    }

    private function logo(array $with = []): array
    {
        $this->kept['logo'] = 'the logo';

        return $with + ['id' => 'p1', 'ref' => 'logo', 'sha256' => hash('sha256', 'the logo'), 'name' => 'Northgate logo', 'page' => 0,
            'rect' => [40, 30, 190, 80], 'on' => 'every', 'width' => 600, 'height' => 200, 'preview' => 'not kept'];
    }

    private function check(FillableTemplate $template, array $pictures, array $removed = [], array $blanks = [self::BLANK], string $pdf = '%PDF-plain')
    {
        return app(FillableTemplates::class)->check($template, $pdf, self::PAGES, [['key' => 'client', 'name' => 'Client']], $blanks, 'consultant:12', $pictures, $removed);
    }

    private function template(string $name = 'Offer letter', ?string $owner = 'consultant:12'): FillableTemplate
    {
        return app(FillableTemplates::class)->create($name, $owner);
    }

    public function test_a_logo_is_set_into_the_pages_and_the_next_change_starts_from_the_clean_one(): void
    {
        $this->service('%PDF-dressed', '%PDF-dressed-2');
        $template = $this->template();
        $first = $this->check($template, [$this->logo()], [['pages' => [0], 'rect' => [300, 30, 400, 60], 'how' => 'image']])->refresh();
        $this->assertSame(['%PDF-dressed', '%PDF-plain'], [$this->kept[$first->file_ref], $this->kept[$first->base()['ref']]]);
        $this->assertSame([hash('sha256', '%PDF-dressed'), hash('sha256', '%PDF-plain')], [$first->file_sha256, $first->base()['sha256']]);
        $this->assertSame(['every', false, 1], [$first->pictures[0]['on'], $first->pictures[0]['behind'], $first->pictures[0]['opacity']]);
        $this->assertArrayNotHasKey('preview', $first->pictures[0]);
        $this->assertSame('image', $first->removed[0]['how']);
        $body = (string) $this->sent[0]['request']->getBody();
        $this->assertStringContainsString((string) json_encode(base64_encode('the logo')), $body);
        $this->assertStringNotContainsString('"ref"', $body, 'where it is stored stays here');

        $second = $this->check($template, [$this->logo(['rect' => [400, 30, 550, 80]])], [], pdf: $this->kept[$first->base()['ref']])->refresh();
        $this->assertStringContainsString('%PDF-plain', (string) $this->sent[1]['request']->getBody());
        $this->assertSame([2, '%PDF-dressed-2'], [$second->number, $this->kept[$second->file_ref]]);
        $this->assertSame(1, $first->refresh()->number);
    }

    public function test_a_document_without_pictures_is_kept_as_it_always_was(): void
    {
        $version = $this->check($this->template(), [])->refresh();
        $this->assertSame([], $this->sent);
        $this->assertNull($version->pictures);
        $this->assertSame(['ref' => $version->file_ref, 'sha256' => $version->file_sha256], $version->base());
    }

    public function test_every_fault_is_named_at_once_and_nothing_is_stored(): void
    {
        $template = $this->template();
        $logo = $this->logo();
        try {
            $this->check($template, [$logo, $logo, ['page' => 7] + $this->logo(['id' => 'p2']), $this->logo(['id' => 'p3', 'ref' => '']), $this->logo(['id' => 'p4', 'on' => 'some']), $this->logo(['id' => 'p5', 'opacity' => 0])],
                [['pages' => [5], 'rect' => [1, 1, 9, 9], 'how' => 'image']], [['type' => 'wish'] + self::BLANK]);
            $this->fail('It should have been refused.');
        } catch (LayoutProblem $e) {
            $this->assertSame(['"Full name" needs a kind of answer.', '"Northgate logo" needs an id of its own.', '"Northgate logo" is not on a page of this document.',
                '"Northgate logo" is missing. Choose it again.', 'Say on which pages "Northgate logo" goes, and how strong it is.', 'A picture you took off is not on this document.'], $e->problems);
        }
        $this->assertSame(['logo'], array_keys($this->kept));
        $this->assertNull($template->refresh()->current());
    }

    public function test_a_stored_picture_that_changed_or_went_is_never_placed(): void
    {
        $this->service('%PDF-dressed');
        $logo = $this->logo();
        $this->kept['logo'] = 'another logo';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Northgate logo');
        $this->check($this->template(), [$logo]);
    }

    public function test_what_an_owner_used_before_is_offered_once_and_only_to_them(): void
    {
        $this->service('%PDF-1', '%PDF-2', '%PDF-3');
        $this->check($this->template('Offer letter'), [$this->logo()]);
        $this->check($this->template('Contract'), [$this->logo(['name' => 'Logo again'])]);
        $this->check($this->template('Theirs', 'consultant:99'), [$this->logo()]);
        $earlier = app(Pictures::class)->earlier('consultant:12');
        $this->assertCount(1, $earlier);
        $this->assertSame([hash('sha256', 'the logo'), 'logo', 600], [$earlier[0]['sha256'], $earlier[0]['ref'], $earlier[0]['width']]);
        $this->assertSame([], app(Pictures::class)->earlier('consultant:1'));
    }

    public function test_a_photo_is_asked_for_checked_and_printed_from_its_own_file(): void
    {
        $blanks = Layout::checked(self::PAGES, [['key' => 'client', 'name' => 'Client']], [self::PHOTO])['blanks'];
        $this->assertSame('fill', $blanks[0]['fit']);
        $this->kept['me'] = 'my face';
        $given = ['ref' => 'me', 'name' => 'me.jpg', 'sha256' => hash('sha256', 'my face'), 'crop' => [0.1, 0, 0.9, 1]];
        $this->assertNull(AnswerSheet::fault($blanks[0], $given));
        foreach (['a word', ['ref' => 'me'], ['crop' => [0.5, 0, 0.5, 1]] + $given, ['crop' => [0, 0, 2, 1]] + $given, ['crop' => [0, 0, 1]] + $given, ['sha256' => 'x'] + $given] as $wrong) {
            $this->assertStringContainsString('picture', (string) AnswerSheet::fault($blanks[0], $wrong));
        }
        $sheet = AnswerSheet::of($blanks, ['face' => $given]);
        $this->assertSame(['image' => base64_encode('my face'), 'crop' => [0.1, 0, 0.9, 1]], $sheet->items(app(FillableFiles::class))[0]['value']);
        $this->assertSame('fill', $sheet->items(app(FillableFiles::class))[0]['fit']);
        $this->assertSame(['face' => 'Add "Photo".'], AnswerSheet::of($blanks, [])->missing('client'));

        $this->kept['me'] = 'somebody else';
        $this->expectException(RuntimeException::class);
        $sheet->items(app(FillableFiles::class));
    }

    public function test_a_photo_place_says_what_is_wrong_with_it(): void
    {
        $this->expectException(LayoutProblem::class);
        $this->expectExceptionMessage('is shown whole, or fills its box.');
        Layout::checked(self::PAGES, [['key' => 'client', 'name' => 'Client']], [['fit' => 'stretch'] + self::PHOTO]);
    }
}
