<?php

namespace Shirahcan\AiClient;

/**
 * What changed between two versions of a document, as ai-service reports it (1.115.0; plan
 * shared-document-tools-2-2026-12-26, 05).
 *
 * ⚠ CODE FOUND EVERY CHANGE; a model only wrote `says` and `summary`, and either may be missing. ⚠ `nothingChanged()` is
 * only ever true when every page of both was read: with nothing found and pages unread, say which were not.
 */
final class DocumentComparison
{
    /**
     * @param  array<string, mixed>  $metadata  counts only: steps, steps_done, changes, unread, same, explained
     * @param  array<string, mixed>  $found  once ready, as ai-ui's `CompareView` takes it: summary, same, changes [{id,
     *                                       kind: changed|added|removed|moved, moved, page_before, page_after, before,
     *                                       after, words_before, words_after, figures, scan, rects_before, rects_after,
     *                                       says}], renumbered, unread, pictures, left_out, pages. Pages count from 0.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly array $metadata = [],
        public readonly array $found = [],
        public readonly ?string $error = null,
    ) {}

    public static function fromAnswer(array $a): self
    {
        return new self((string) ($a['id'] ?? ''), (string) ($a['status'] ?? DocumentToolRun::FAILED), (array) ($a['metadata'] ?? []),
            (array) ($a['comparison'] ?? []), isset($a['error']) ? (string) $a['error'] : null);
    }

    public function isReady(): bool
    {
        return $this->status === DocumentToolRun::READY;
    }

    public function isFailed(): bool
    {
        return $this->status === DocumentToolRun::FAILED;
    }

    public function isPending(): bool
    {
        return in_array($this->status, [DocumentToolRun::QUEUED, DocumentToolRun::WORKING], true);
    }

    /** @return list<array<string, mixed>> */
    public function changes(): array
    {
        return array_values((array) ($this->found['changes'] ?? []));
    }

    public function nothingChanged(): bool
    {
        return $this->isReady() && ($this->found['same'] ?? false) === true;
    }

    /** Pages nobody could read, counted from 0. @return array{before: list<int>, after: list<int>} */
    public function unread(): array
    {
        return ['before' => array_values((array) ($this->found['unread']['before'] ?? [])),
            'after' => array_values((array) ($this->found['unread']['after'] ?? []))];
    }
}
