<?php

namespace Shirahcan\AiClient;

/**
 * Every page's words, as ai-service reports them (Portify plan shared-document-tools-2-2026-12-26, 09).
 *
 * ⚠ A PAGE THAT IS `unread` WAS NOT LOOKED AT: never say that something is not in a document that has one.
 */
final class DocumentWords
{
    public const FROM_FILE = 'file';

    public const FROM_PICTURE = 'picture';

    public const UNREAD = 'unread';

    /**
     * @param  list<array{page: int, text: string, read: string}>  $pages  counted from 1, once ready
     * @param  array<string, mixed>  $metadata  total, scanned, unread, steps, steps_done
     */
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly array $pages = [],
        public readonly array $metadata = [],
        public readonly ?string $error = null,
    ) {}

    public static function fromAnswer(array $a): self
    {
        return new self((string) ($a['id'] ?? ''), (string) ($a['status'] ?? DocumentToolRun::FAILED),
            array_values(array_map(fn ($p) => ['page' => (int) ($p['page'] ?? 0), 'text' => (string) ($p['text'] ?? ''), 'read' => (string) ($p['read'] ?? self::UNREAD)],
                array_filter((array) ($a['pages'] ?? []), is_array(...)))),
            (array) ($a['metadata'] ?? []), isset($a['error']) ? (string) $a['error'] : null);
    }

    public function isReady(): bool
    {
        return $this->status === DocumentToolRun::READY;
    }

    public function isPending(): bool
    {
        return in_array($this->status, [DocumentToolRun::QUEUED, DocumentToolRun::WORKING], true);
    }

    /** The file itself (damaged, locked): reading it again fails the same way. */
    public function isTheFilesFault(): bool
    {
        return $this->status === DocumentToolRun::FAILED && ($this->metadata['because'] ?? null) === 'file';
    }

    /** Every page's words as one text, a blank line between pages. ⚠ Look at unread() before treating it as the whole document. */
    public function text(): string
    {
        return implode("\n\n", array_filter(array_map(fn (array $page) => trim($page['text']), $this->pages), fn (string $t) => $t !== ''));
    }

    /** Pages nobody read, those past the end of a very long document included. */
    public function unread(): int
    {
        return count(array_filter($this->pages, fn ($p) => $p['read'] === self::UNREAD))
            + max(0, (int) ($this->metadata['total'] ?? 0) - count($this->pages));
    }
}
