<?php

namespace Shirahcan\AiClient;

use Shirahcan\AiClient\Exceptions\AiUnavailableException;

/**
 * A prepared PDF with answers and signatures set onto it, flat (1.108.0; Portify plan fillable-documents-2026-12-24).
 *
 * Keep `sha256` in your own records: isUnchanged() then says whether a copy somebody brings back is this exact file.
 * It proves the bytes, not who signed; who, when and how is the signing record you passed in and your own events.
 */
final class FilledDocument
{
    /**
     * @param  list<string>  $tight  ids of places whose text had to shrink a lot to fit
     * @param  list<string>  $signed  whole(): files whose digital signature is only printed in here (1.135.0)
     * @param  list<string>  $forms  whole(): government forms that show only their "Please wait" page in here (1.135.0)
     */
    public function __construct(
        public readonly string $pdf,
        public readonly string $sha256,
        public readonly array $tight = [],
        public readonly int $pages = 0,
        public readonly int $recordPages = 0,
        public readonly array $signed = [],
        public readonly array $forms = [],
    ) {}

    public static function fromAnswer(array $a): self
    {
        $pdf = base64_decode((string) ($a['pdf'] ?? ''), true);
        $hash = (string) ($a['sha256'] ?? '');
        if ($pdf === false || ! str_starts_with($pdf, '%PDF-') || ! self::isUnchanged($pdf, $hash)) {
            throw new AiUnavailableException('The filled document did not arrive whole. Nothing was changed.');
        }

        return new self($pdf, $hash, array_values((array) ($a['tight'] ?? [])), (int) (is_array($a['pages'] ?? 0) ? count($a['pages']) : ($a['pages'] ?? 0)),
            (int) ($a['record_pages'] ?? 0), array_values((array) ($a['signed'] ?? [])), array_values((array) ($a['forms'] ?? [])));
    }

    public static function isUnchanged(string $bytes, string $sha256): bool
    {
        return $sha256 !== '' && hash_equals(strtolower($sha256), hash('sha256', $bytes));
    }
}
