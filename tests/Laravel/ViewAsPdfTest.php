<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiClientServiceProvider;
use Shirahcan\AiClient\Laravel\Documents\ViewAsPdf;

/** 1.111.0: an Office file seen as pages, at the address it is already served from. */
class ViewAsPdfTest extends TestCase
{
    private const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    protected function getPackageProviders($app): array
    {
        return [AiClientServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(ViewAsPdf::class)->group(function () {
            Route::get('/plain/{type}', fn (string $type) => response('PKdocx', 200, [
                'Content-Type' => $type === 'word' ? self::DOCX : ($type === 'vague' ? 'application/octet-stream' : 'image/png'),
                'Content-Disposition' => 'attachment; filename="Résumé Ana.docx"',
            ]));
            Route::get('/streamed', fn () => response()->streamDownload(function () {
                echo 'PKfirst';
                flush();
                echo str_repeat('x', 70000).'last';
            }, 'letter.docx', ['Content-Type' => self::DOCX]));
            Route::get('/on-disk', function () {
                $path = tempnam(sys_get_temp_dir(), 'v').'.xlsx';
                file_put_contents($path, 'PKsheet');

                return response()->file($path, ['Content-Type' => 'application/octet-stream']);
            });
            Route::get('/refused', fn () => response()->json(['message' => 'No.'], 403));
        });
    }

    private function answers(Response ...$responses): void
    {
        $this->sent = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(AiClient::class, new AiClient('http://127.0.0.1:8007', 'k', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/'])));
    }

    private function pages(string $pdf = '%PDF-pages'): Response
    {
        return new Response(200, [], (string) json_encode(['pdf' => base64_encode($pdf), 'sha256' => hash('sha256', $pdf)]));
    }

    public function test_a_word_file_is_seen_as_pages_once_and_then_from_what_was_kept(): void
    {
        $this->answers($this->pages());
        foreach ([1, 2] as $_) {
            $seen = $this->get('/plain/word', ['X-View-As' => 'pdf'])->assertOk()->assertHeader('X-View-As', 'pdf')->assertHeader('Content-Type', 'application/pdf');
            $this->assertSame('%PDF-pages', $seen->getContent());
            $this->assertStringStartsWith('inline;', (string) $seen->headers->get('Content-Disposition'));
            $this->assertStringContainsString(rawurlencode('Résumé Ana.pdf'), (string) $seen->headers->get('Content-Disposition'));
        }
        $this->assertCount(1, $this->sent);
        $this->assertStringNotContainsString('Ana', (string) $this->sent[0]['request']->getBody());  // a person's name is not sent
    }

    public function test_a_link_can_ask_too_and_a_vague_type_goes_by_its_name(): void
    {
        $this->answers($this->pages(), $this->pages());
        $this->get('/plain/vague?view_as=pdf')->assertHeader('X-View-As', 'pdf');
        $this->get('/on-disk?view_as=pdf')->assertHeader('X-View-As', 'pdf');
        $this->assertStringContainsString('filename="document.xlsx"', (string) $this->sent[1]['request']->getBody());
    }

    public function test_nothing_changes_for_what_was_not_asked_is_not_office_or_was_refused(): void
    {
        $this->answers();
        $this->assertSame('PKdocx', $this->get('/plain/word')->getContent());
        $this->get('/plain/picture?view_as=pdf')->assertHeader('Content-Type', 'image/png')->assertHeaderMissing('X-View-As');
        $this->get('/refused?view_as=pdf')->assertForbidden()->assertJson(['message' => 'No.']);
        $this->assertSame([], $this->sent);
    }

    public function test_a_file_that_cannot_be_laid_out_still_arrives_whole(): void
    {
        $this->answers(new Response(422, [], '{"error":"cannot_make_pdf","message":"The file is damaged."}'));
        $got = $this->get('/streamed?view_as=pdf')->assertOk()->assertHeader('X-View-As', 'original');
        $this->assertSame('PKfirst'.str_repeat('x', 70000).'last', $got->getContent());
        $this->assertStringContainsString('letter.docx', (string) $got->headers->get('Content-Disposition'));
        $this->assertStringContainsString('PKfirst', (string) $this->sent[0]['request']->getBody());
    }
}
