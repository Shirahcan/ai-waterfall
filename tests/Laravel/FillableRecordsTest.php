<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use Illuminate\Support\Facades\DB;
use LogicException;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\Fillable\FillableFiles;
use Shirahcan\AiClient\Laravel\Fillable\FillableTemplates;
use Shirahcan\AiClient\Laravel\Fillable\LayoutProblem;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableRequest;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableTemplate;
use Shirahcan\AiClient\Laravel\Fillable\Trail;

/** 1.108.0 (Portify plan fillable-documents-2026-12-24, 04a): checked, frozen layouts; encrypted answers; a trail that shows tampering. */
class FillableRecordsTest extends TestCase
{
    private const PAGES = [['width' => 612, 'height' => 792]];

    private const ROLES = [['key' => 'client', 'name' => 'Client']];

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
        $this->app->instance(FillableFiles::class, new class implements FillableFiles
        {
            public array $kept = [];

            public function put(string $bytes, string $filename): string
            {
                $this->kept[] = $bytes;

                return 'file:'.count($this->kept);
            }

            public function get(string $ref): ?string
            {
                return $this->kept[(int) substr($ref, 5) - 1] ?? null;
            }
        });
    }

    private function blank(array $with = []): array
    {
        return $with + ['id' => 'b1', 'page' => 0, 'rect' => [60, 100, 260, 116], 'type' => 'text', 'label' => 'Full name', 'role' => 'client'];
    }

    private function check(FillableTemplate $template, array $blanks, string $pdf = '%PDF-fixed')
    {
        return app(FillableTemplates::class)->check($template, $pdf, self::PAGES, self::ROLES, $blanks, 'consultant:12');
    }

    public function test_a_checked_layout_is_frozen_and_a_correction_is_the_next_version(): void
    {
        $template = app(FillableTemplates::class)->create('Retainer', 'consultant:12');
        $this->assertNull($template->current());
        $first = $this->check($template, [$this->blank(['near' => 'not kept', 'place' => 'measured'])]);
        $second = $this->check($template, [$this->blank(['label' => 'Legal name'])], '%PDF-fixed-2');
        $this->assertSame([1, 2, 2], [$first->number, $second->number, $template->refresh()->current()->number]);
        $this->assertSame('Full name', $first->refresh()->blanks[0]['label']);
        $this->assertArrayNotHasKey('near', $first->blanks[0]);
        $this->assertSame(hash('sha256', app(FillableFiles::class)->get($second->file_ref)), $second->file_sha256);
        $this->expectException(LogicException::class);
        $first->update(['checked_by_ref' => 'somebody else']);
    }

    public function test_a_repeat_goes_with_the_first_one_and_only_writing_can_be_repeated(): void
    {
        $template = app(FillableTemplates::class)->create('Retainer');
        $kept = array_column($this->check($template, [
            $this->blank(['required' => true]),
            $this->blank(['id' => 'b2', 'role' => null, 'type' => 'long_text', 'same_as' => 'b1', 'show_when' => ['blank' => 'b1', 'is' => 'x']]),
            $this->blank(['id' => 'b3', 'same_as' => 'b2']),
            $this->blank(['id' => 'b4', 'show_when' => ['blank' => 'b3', 'is' => 'Ana']]),
        ])->blanks, null, 'id');
        $this->assertSame(['client', true, 'b1', false], [$kept['b2']['role'], $kept['b2']['required'], $kept['b2']['same_as'], isset($kept['b2']['show_when'])]);
        $this->assertSame(['b1', 'b1'], [$kept['b3']['same_as'], $kept['b4']['show_when']['blank']]);

        $sign = fn (string $id, string $as) => $this->blank(['id' => $id, 'label' => $id, 'type' => 'initials', 'same_as' => $as]);
        foreach ([[$sign('b2', 'b1'), $this->blank()], [$sign('b1', 'b2'), $sign('b2', 'b1')], [$this->blank(['same_as' => 'gone'])],
            [$this->blank(['show_when' => ['blank' => 'b2', 'is' => 'x']]), $this->blank(['id' => 'b2', 'same_as' => 'b1'])]] as $wrong) {
            try {
                $this->check($template, $wrong);
                $this->fail('It should have been refused.');
            } catch (LayoutProblem $e) {
                $this->assertMatchesRegularExpression('/cannot repeat that answer|in a circle/', $e->problems[0]);
            }
        }
    }

    public function test_a_layout_names_every_problem_at_once_and_stores_nothing(): void
    {
        $template = app(FillableTemplates::class)->create('Retainer');
        try {
            $this->check($template, [
                $this->blank(['label' => '']),
                $this->blank(['id' => 'b2', 'label' => 'City', 'rect' => [600, 100, 700, 116]]),
                $this->blank(['id' => 'b3', 'label' => 'Province', 'type' => 'choice']),
                $this->blank(['id' => 'b4', 'label' => 'Sign here', 'type' => 'signature', 'role' => null]),
                $this->blank(['id' => 'b5', 'label' => 'Spouse', 'role' => 'spouse', 'page' => 3]),
                $this->blank(['id' => 'b6', 'label' => 'Why', 'show_when' => ['blank' => 'b7', 'is' => true]]),
                $this->blank(['id' => 'b7', 'label' => 'Refused', 'type' => 'checkbox', 'show_when' => ['blank' => 'b6', 'is' => 'x']]),
                $this->blank(['id' => 'b8', 'label' => 'When', 'show_when' => ['blank' => 'gone', 'is' => true]]),
            ]);
            $this->fail('It should have been refused.');
        } catch (LayoutProblem $e) {
            $this->assertSame(['Blank b1 needs a label.', '"City" is outside its page.', '"Province" needs answers to choose from.',
                '"Sign here" needs a person to sign it.', '"Spouse" is not on a page of this document.', '"Spouse" belongs to somebody who is not on the list.',
                '"Why" depends on itself, in a circle.', '"Refused" depends on itself, in a circle.', '"When" depends on an answer that is not in this document.'], $e->problems);
        }
        $this->assertSame([], app(FillableFiles::class)->kept);
        $this->assertSame(0, $template->versions()->count());
    }

    public function test_answers_are_unreadable_in_the_database_and_the_trail_shows_any_change(): void
    {
        $version = $this->check(app(FillableTemplates::class)->create('Retainer'), [$this->blank()]);
        $request = FillableRequest::query()->create(['version_id' => $version->id, 'sender_ref' => 'consultant:12', 'title' => 'Retainer']);
        $answer = $request->answers()->create(['blank_id' => 'b1', 'value' => 'Zoë Ferreira', 'source' => 'person']);
        $this->assertStringNotContainsString('Ferreira', DB::table('fillable_answers')->value('value'));
        $this->assertSame('Zoë Ferreira', $answer->refresh()->value);

        $trail = app(Trail::class);
        foreach (['sent', 'opened', 'signed'] as $kind) {
            $trail->add($request, $kind, details: ['zone' => 'America/Toronto', 'a' => 1], from: ['actor' => 'Zoë', 'ip' => '203.0.113.9']);
        }
        $head = $trail->head($request);
        $this->assertTrue($trail->intact($request, $head));

        DB::table('fillable_events')->where('number', 2)->update(['ip' => '203.0.113.10']);
        $this->assertFalse($trail->intact($request));
        DB::table('fillable_events')->where('number', 2)->update(['ip' => '203.0.113.9']);
        $this->assertTrue($trail->intact($request));
        DB::table('fillable_events')->where('number', 3)->delete();
        $this->assertTrue($trail->intact($request), 'the rows alone cannot tell the last one is gone');
        $this->assertFalse($trail->intact($request, $head), 'the hash printed on the document can');
    }
}
