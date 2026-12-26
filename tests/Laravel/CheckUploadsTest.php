<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\DocumentQuality\CheckDocumentQualityJob;
use Shirahcan\AiClient\Laravel\DocumentQuality\CheckUploads;
use Shirahcan\AiClient\Laravel\DocumentQuality\DocumentQualities;
use Shirahcan\AiClient\Laravel\DocumentQuality\UploadCheckRoutes;
use Shirahcan\AiClient\Laravel\DocumentQuality\UploadChecks;

/**
 * Any upload is checked (1.134.0). ⚠ What this guards: the upload never fails or changes because of it, no copy of a
 * document stays behind, a document is checked once, and only the pass opens the answer.
 */
class CheckUploadsTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [AiClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function defineRoutes($router): void
    {
        Route::middleware(CheckUploads::class)->group(function () {
            Route::post('takes', function () {
                request()->file('file')->move(sys_get_temp_dir(), 'moved-by-the-route');

                return response()->json(['ok' => true], 201);
            });
            Route::post('takes-many', fn () => response()->json(['ok' => true]));
            Route::post('refuses', fn () => response()->json(['message' => 'No.'], 422));
            foreach (['stores' => 200, 'stores-then-refuses' => 422] as $path => $status) {
                Route::post($path, function (DocumentQualities $store) use ($status) {
                    $store->stored('doc-1', (string) file_get_contents(request()->file('file')->getRealPath()));

                    return response()->json(['ok' => true], $status);
                });
            }
            Route::post('asks-itself', function (DocumentQualities $store) {
                $store->ask('checklist:7');

                return response()->json(['ok' => true]);
            });
        });
        UploadCheckRoutes::mount();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        File::deleteDirectory(storage_path('app/ai-upload-checks'));
        Queue::fake();
    }

    private function photo(string $name = 'passport.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "\xFF\xD8\xFF a photo");
    }

    /** @return list<string> */
    private function waiting(): array
    {
        return is_dir(storage_path('app/ai-upload-checks')) ? array_map(fn ($f) => $f->getFilename(), File::files(storage_path('app/ai-upload-checks'))) : [];
    }

    public function test_an_upload_is_checked_and_its_pass_opens_the_answer(): void
    {
        $answer = $this->post('takes', ['file' => $this->photo()])->assertCreated()->assertJson(['ok' => true]);
        $pass = (string) $answer->headers->get(CheckUploads::HEADER);

        Queue::assertPushed(CheckDocumentQualityJob::class, 1);
        $ref = Queue::pushed(CheckDocumentQualityJob::class)->first()->ref;
        $this->assertSame("\xFF\xD8\xFF a photo", app(UploadChecks::class)->bytes($ref)['bytes']);
        $this->assertStringNotContainsString('passport', json_encode($this->waiting()).app(UploadChecks::class)->bytes($ref)['name']);

        $this->postJson('ai/upload-checks', ['passes' => [$pass]])->assertOk()->assertJsonPath("data.notes.{$pass}.status", 'checking');
        app(DocumentQualities::class)->remember($ref, ['verdict' => 'poor', 'problems' => ['blurry']]);
        $this->postJson('ai/upload-checks', ['passes' => [$pass, 'made up']])->assertOk()
            ->assertJsonPath("data.notes.{$pass}.verdict", 'poor')->assertJsonPath('data.notes.made up', null);
        app(DocumentQualities::class)->remember($ref, ['verdict' => 'good']);
        $this->postJson('ai/upload-checks', ['passes' => [$pass]])->assertJsonPath("data.notes.{$pass}", null);
    }

    public function test_several_files_keep_their_order_and_one_that_cannot_be_blurred_has_no_pass(): void
    {
        $answer = $this->post('takes-many', ['files' => [$this->photo(), UploadedFile::fake()->createWithContent('letter.docx', 'PK word'), $this->photo('b.jpg')]])->assertOk();
        $passes = explode(',', (string) $answer->headers->get(CheckUploads::HEADER));

        $this->assertCount(3, $passes);
        $this->assertSame('', $passes[1]);
        $this->assertCount(2, $this->waiting());
    }

    /** The note used to be the sender's alone, in that tab, and was gone the next day. */
    public function test_the_answer_belongs_to_the_document_wherever_and_whenever_it_is_stored(): void
    {
        $store = app(DocumentQualities::class);
        $bytes = "\xFF\xD8\xFF a photo";
        $this->post('stores', ['file' => $this->photo()])->assertOk();
        $this->assertSame([], $store->notesOnStored(['doc-1']), 'nobody else is told it is being looked at');
        $job = Queue::pushed(CheckDocumentQualityJob::class)->first();
        $store->checking($job->ref, 'q1', hash('sha256', $bytes));
        $store->remember($job->ref, ['verdict' => 'poor', 'problems' => ['blurry']]);
        $this->assertSame(['blurry'], $store->notesOnStored(['doc-1', null, 'never-checked'])['doc-1']['problems']);

        // A copy, or the same file kept days later: no upload around it, and no second check.
        $this->travel(9)->days();
        $store->startListening();
        $store->stored('copy', $bytes);
        $store->stored('other', 'a file nobody checked');
        $this->assertSame('poor', $store->notesOnStored(['copy', 'other'])['copy']['verdict']);
        $this->assertNull($store->state('stored:other'));
        Queue::assertPushed(CheckDocumentQualityJob::class, 1);

        $store->removed('copy');
        $this->assertSame(['doc-1'], array_keys($store->notesOnStored(['copy', 'doc-1'])));
    }

    public function test_a_document_stored_by_an_upload_that_was_then_refused_waits_for_nothing(): void
    {
        $this->post('stores-then-refuses', ['file' => $this->photo()])->assertStatus(422);

        $this->assertNull(app(DocumentQualities::class)->state('stored:doc-1'));
    }

    /** ai-service refuses one over 15 MB, and every such upload was reported as an error. */
    public function test_a_file_too_large_to_be_looked_at_is_not_sent(): void
    {
        $large = "\xFF\xD8\xFF".str_repeat('x', CheckDocumentQualityJob::MAX_BYTES);
        $answer = $this->post('takes', ['file' => UploadedFile::fake()->createWithContent('scan.jpg', $large)])->assertCreated();

        $this->assertNull($answer->headers->get(CheckUploads::HEADER));
        $this->assertSame([], $this->waiting());
        Queue::assertNothingPushed();
        $this->assertFalse(CheckDocumentQualityJob::canBeChecked($large), 'nor one the product asks about itself');
    }

    public function test_a_refused_upload_leaves_nothing(): void
    {
        $answer = $this->post('refuses', ['file' => $this->photo()])->assertStatus(422);

        $this->assertNull($answer->headers->get(CheckUploads::HEADER));
        $this->assertSame([], $this->waiting());
        Queue::assertNothingPushed();
    }

    public function test_a_route_that_asks_about_its_own_document_is_checked_once(): void
    {
        $answer = $this->post('asks-itself', ['file' => $this->photo()])->assertOk();

        Queue::assertPushed(CheckDocumentQualityJob::class, 1);
        $this->assertSame([], $this->waiting());
        $pass = (string) $answer->headers->get(CheckUploads::HEADER);
        app(DocumentQualities::class)->remember('checklist:7', ['verdict' => 'look', 'problems' => ['dark']]);
        $this->postJson('ai/upload-checks', ['passes' => [$pass]])->assertJsonPath("data.notes.{$pass}.verdict", 'look');
    }

    public function test_a_check_that_cannot_be_made_never_touches_the_upload(): void
    {
        DB::statement('drop table '.DocumentQualities::TABLE);

        $this->post('takes', ['file' => $this->photo()])->assertCreated();
        $this->post('takes-many', [])->assertOk();
    }

    public function test_a_copy_nobody_came_for_is_deleted(): void
    {
        $this->post('takes', ['file' => $this->photo()]);
        touch(storage_path('app/ai-upload-checks/'.$this->waiting()[0]), time() - 7200);
        $this->post('takes', ['file' => $this->photo()]);

        $this->assertCount(1, $this->waiting());
        $this->assertNull(app(UploadChecks::class)->bytes('upload:../../../../.env'));
    }
}
