<?php

namespace Shirahcan\AiClient;

/**
 * Where each document starts in a scan of several papers, as ai-service proposes it (1.124.0; plan
 * shared-document-tools-2-2026-12-26, 06).
 *
 * ⚠ A PROPOSAL. A person confirms it, then `documents()->pages()` cuts. Every page is in exactly one document, whatever
 * the model said; a page it could not look at has `seen` false and stays with the one before it.
 */
final class SortedScan
{
    /**
     * @param  array<string, mixed>  $metadata  counts only: steps, steps_done, total, documents, unseen
     * @param  list<array{what: string, whose: ?string, match: ?string, sure: string, pages: list<array{page: int, turn: int, blank: bool, seen: bool}>}>  $documents
     */
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly array $metadata = [],
        public readonly array $documents = [],
        public readonly ?string $error = null,
    ) {}

    public static function fromAnswer(array $a): self
    {
        return new self((string) ($a['id'] ?? ''), (string) ($a['status'] ?? DocumentToolRun::FAILED), (array) ($a['metadata'] ?? []),
            array_values((array) ($a['sorted']['documents'] ?? [])), isset($a['error']) ? (string) $a['error'] : null);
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
