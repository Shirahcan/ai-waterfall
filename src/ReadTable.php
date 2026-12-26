<?php

namespace Shirahcan\AiClient;

/**
 * A spreadsheet of people as rows, and which of its columns answer what was wanted (1.132.0; Portify plan
 * shared-document-tools-2-2026-12-26, 12). The matches are a PROPOSAL: a person confirms them.
 */
final class ReadTable
{
    /**
     * @param  list<array{title: string, kind: string}>  $columns  kind: text, date (cells are YYYY-MM-DD) or number
     * @param  list<list<string>>  $rows
     * @param  int  $leftOut  rows over the most that are read
     * @param  list<?array{columns: list<int>, sure: string}>  $matches  one for each of `wanted`; columns counted from 0
     */
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly array $columns = [],
        public readonly array $rows = [],
        public readonly int $leftOut = 0,
        public readonly array $matches = [],
        public readonly ?string $error = null,
    ) {}

    public static function fromAnswer(array $a): self
    {
        $t = (array) ($a['table'] ?? []);

        return new self((string) ($a['id'] ?? ''), (string) ($a['status'] ?? DocumentToolRun::FAILED), array_values((array) ($t['columns'] ?? [])),
            array_values((array) ($t['rows'] ?? [])), (int) ($t['left_out'] ?? 0), array_values((array) ($t['matches'] ?? [])),
            isset($a['error']) ? (string) $a['error'] : null);
    }

    public function isReady(): bool
    {
        return $this->status === DocumentToolRun::READY;
    }

    public function isFailed(): bool
    {
        return $this->status === DocumentToolRun::FAILED;
    }
}
