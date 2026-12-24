<?php

namespace Shirahcan\AiClient;

/** A PDF with real fields, made by AiDocuments::formPdf() (1.111.0). */
final class FormDocument
{
    /** @param  list<string>  $leftOut  ids of blanks a form cannot hold (a place to attach a file) */
    public function __construct(
        public readonly string $pdf,
        public readonly int $fields = 0,
        public readonly array $leftOut = [],
    ) {}
}
