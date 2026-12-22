<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

/**
 * A reader reported a problem in a document's translation (1.107.0). The product listens and puts it where its team
 * reads reports. `$note` is what the person typed; the document's own passages are not carried.
 */
final class TranslationReported
{
    public function __construct(
        public readonly string $ref,
        public readonly string $target,
        public readonly ?string $documentLanguage,
        public readonly string $note,
        public readonly ?string $by,
        public readonly int $noteId,
    ) {}
}
