<?php

namespace Shirahcan\AiClient\Laravel\TranslationPacks;

use Closure;

/**
 * Who is asking about which document, said by the PRODUCT after its own permission check (1.127.0). The closures run only
 * when their answer is needed: a page that only looks never opens the file.
 */
final class TranslationPackSender
{
    /**
     * @param  bool  $mayAsk  may send, accept and cancel; false only sees where it stands
     * @param  Closure(): array{bytes: string, name: string, mime: string, from: ?string, title: string}  $document
     * @param  Closure(): list<array{email: ?string, who: string}>  $onTheFile  everybody whose translation would be refused
     * @param  Closure(string $pdf, TranslationPack $pack): void  $use  puts the accepted file where documents are kept
     */
    public function __construct(
        public readonly string $subjectRef,
        public readonly string $documentRef,
        public readonly string $person,
        public readonly bool $mayAsk,
        public readonly Closure $document,
        public readonly Closure $onTheFile,
        public readonly Closure $use,
    ) {}
}
