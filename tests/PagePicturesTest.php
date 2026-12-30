<?php

namespace Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiDocuments;
use Shirahcan\AiClient\Exceptions\AiUnavailableException;

/** 1.153.0: logos and pictures on documents (Portify plan pictures-on-documents-2026-12-30). */
class PagePicturesTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    private function documents(array ...$answers): AiDocuments
    {
        $stack = HandlerStack::create(new MockHandler(array_map(fn (array $a) => new Response(200, [], json_encode($a)), $answers)));
        $stack->push(Middleware::history($this->sent));

        return (new AiClient('http://127.0.0.1:8007', 'k', 60, new Guzzle(['handler' => $stack, 'base_uri' => 'http://127.0.0.1:8007/'])))->documents();
    }

    private function asked(int $n): array
    {
        return [$this->sent[$n]['request']->getUri()->getPath(), (string) $this->sent[$n]['request']->getBody()];
    }

    public function test_what_a_page_carries_is_found_taken_and_tidied(): void
    {
        $logo = ['image' => base64_encode('logo'), 'mime' => 'image/png', 'sha256' => hash('sha256', 'logo'), 'width' => 600, 'height' => 200, 'clear' => true];
        $documents = $this->documents(
            ['pages' => 1, 'sizes' => [['width' => 612, 'height' => 792.5]], 'pictures' => [$logo + ['id' => 'p1', 'page' => 0, 'pages' => [0, 1, 2], 'rect' => [40, 30, 190, 80], 'how' => 'image']]],
            $logo + ['cleared' => true, 'how' => 'scan'],
            ['mime' => 'image/jpeg', 'clear' => false, 'cleared' => false] + $logo,
        );
        $all = $documents->findPictures('%PDF-letter');
        $this->assertSame([['width' => 612.0, 'height' => 792.5]], $all->pages);
        $found = $all->pictures[0];
        $this->assertSame(['p1', 0, [0, 1, 2], [40.0, 30.0, 190.0, 80.0], 'image', 'logo', 600], [$found->id, $found->page, $found->pages, $found->rect, $found->how, $found->bytes, $found->width]);
        $this->assertTrue($documents->takePicture('%PDF-letter', 2, [1, 2, 3, 4])->cleared);
        $this->assertSame('logo.jpg', $documents->tidyPicture('raw')->filename('logo'));
        $this->assertSame(['/api/v1/documents/page-images/find', '/api/v1/documents/page-images/take', '/api/v1/documents/page-images/tidy'], array_column(array_map($this->asked(...), [0, 1, 2]), 0));
        $this->assertStringContainsString('[1,2,3,4]', $this->asked(1)[1]);
    }

    public function test_a_picture_that_did_not_arrive_whole_is_never_used(): void
    {
        $this->expectException(AiUnavailableException::class);
        $this->documents(['image' => base64_encode('lo'), 'sha256' => hash('sha256', 'logo')])->tidyPicture('raw');
    }

    public function test_pictures_are_placed_and_old_ones_taken_off(): void
    {
        $done = $this->documents(['pdf' => base64_encode('%PDF-dressed'), 'sha256' => hash('sha256', '%PDF-dressed'), 'placed' => 3, 'removed' => 1, 'pages' => 3])
            ->placePictures('%PDF-plain', [['id' => 'logo', 'bytes' => 'raw logo', 'page' => 0, 'rect' => [40, 30, 190, 80], 'on' => 'every']],
                [['pages' => [0], 'rect' => [1, 1, 9, 9], 'how' => 'image']]);
        $this->assertSame(['%PDF-dressed', 3], [$done->pdf, $done->pages]);
        [$path, $body] = $this->asked(0);
        $this->assertSame('/api/v1/documents/page-images/place', $path);
        foreach (['"on":"every"', json_encode(base64_encode('raw logo')), '"how":"image"', '%PDF-plain'] as $said) {
            $this->assertStringContainsString($said, $body);
        }
        $this->assertStringNotContainsString('"bytes"', $body);
    }

    public function test_a_product_says_when_its_screens_know_photos_and_when_a_scan_keeps_its_logo(): void
    {
        $documents = $this->documents(...array_fill(0, 6, ['id' => 'x', 'status' => 'queued']));
        $documents->fillable('a', 'a.pdf');
        $documents->fillable('a', 'a.pdf', photos: true);
        $documents->reviseFillable('%PDF', [], [], photos: true);
        $documents->translate('a', 'a.pdf', 'French', keepLook: true);
        $documents->translate('a', 'a.pdf', 'French', keepLook: true, keepPictures: true);
        $documents->translate('a', 'a.pdf', 'French', keepPictures: true);
        $body = fn (int $n) => $this->asked($n)[1];
        $this->assertStringNotContainsString('name="photos"', $body(0));
        $this->assertStringContainsString('name="photos"', $body(1));
        $this->assertStringContainsString('name="photos"', $body(2));
        $this->assertStringNotContainsString('page_pictures', $body(3));
        $this->assertStringContainsString('page_pictures', $body(4));
        $this->assertStringNotContainsString('rewrite_as', $body(5), 'pictures go back only onto a page drawn again');
    }
}
