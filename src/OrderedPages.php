<?php

namespace Shirahcan\AiClient;

/**
 * Loose pages in the order they should be read, as ai-service proposes it (1.129.0; plan
 * shared-document-tools-2-2026-12-26, 01b).
 *
 * ⚠ A PROPOSAL. A person looks at it, then `documents()->pages()` makes the PDF. Every page that was sent is here exactly
 * once, whatever the model said. `page` is its place in the pages that were SENT, from 1, not a page of a file.
 */
final class OrderedPages
{
    /**
     * @param  array<string, mixed>  $metadata  steps, steps_done, total, unseen, moved (false: they were in order already)
     * @param  list<array{page: int, turn: int, blank: bool, seen: bool}>  $pages  in the new order; `turn` is on top of the `rotate` sent
     */
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly array $metadata = [],
        public readonly array $pages = [],
        public readonly string $sure = 'low',
        public readonly ?string $error = null,
    ) {}

    public static function fromAnswer(array $a): self
    {
        return new self((string) ($a['id'] ?? ''), (string) ($a['status'] ?? DocumentToolRun::FAILED), (array) ($a['metadata'] ?? []),
            array_values((array) ($a['ordered']['pages'] ?? [])), (string) ($a['ordered']['sure'] ?? 'low'), isset($a['error']) ? (string) $a['error'] : null);
    }

    public function isReady(): bool
    {
        return $this->status === DocumentToolRun::READY;
    }
}
