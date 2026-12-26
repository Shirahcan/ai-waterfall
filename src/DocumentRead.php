<?php

namespace Shirahcan\AiClient;

/**
 * Facts read out of one document, as ai-service reports them (1.113.0; plan shared-document-tools-2-2026-12-26, 07).
 *
 * ⚠ NULL MEANS IT IS NOT THERE, and never that all is well: a missing expiry date is a question for a person. Never put a
 * value over something a person typed, and show `needsALook()` ones as something to check.
 */
final class DocumentRead
{
    /**
     * @param  array<string, ?DocumentValue>  $values  every field asked for, once ready
     * @param  array<string, mixed>  $metadata  counts and keys only: pages, pages_read, found, to_check, left_out
     */
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly array $values = [],
        public readonly array $metadata = [],
        public readonly ?string $error = null,
        public readonly bool $cached = false,
    ) {}

    public static function fromAnswer(array $a): self
    {
        return new self((string) ($a['id'] ?? ''), (string) ($a['status'] ?? DocumentToolRun::FAILED),
            array_map(fn ($v) => is_array($v) ? DocumentValue::fromAnswer($v) : null, (array) ($a['values'] ?? [])),
            (array) ($a['metadata'] ?? []), isset($a['error']) ? (string) $a['error'] : null, (bool) ($a['cached'] ?? false));
    }

    public function isReady(): bool
    {
        return $this->status === DocumentToolRun::READY;
    }

    public function isFailed(): bool
    {
        return $this->status === DocumentToolRun::FAILED;
    }

    /** The file itself (damaged, locked): reading it again fails the same way, so a person sends another copy. */
    public function isTheFilesFault(): bool
    {
        return $this->isFailed() && ($this->metadata['because'] ?? null) === 'file';
    }

    public function isPending(): bool
    {
        return in_array($this->status, [DocumentToolRun::QUEUED, DocumentToolRun::WORKING], true);
    }

    /** One fact's value, or null when the document does not say. */
    public function get(string $key): string|int|float|bool|array|null
    {
        return ($this->values[$key] ?? null)?->value;
    }

    /** Plain key => value, null for what is not there: for a caller that keeps values only. @return array<string, mixed> */
    public function plain(): array
    {
        return array_map(fn (?DocumentValue $v) => $v?->value, $this->values);
    }

    /** Those a person should hold against the document before they are used. @return array<string, DocumentValue> */
    public function needsALook(): array
    {
        return array_filter($this->values, fn (?DocumentValue $v) => $v !== null && $v->needsALook());
    }

    /** Only part of a long document was read, so a missing fact may still be further on. */
    public function wasCutShort(): bool
    {
        return (int) ($this->metadata['pages'] ?? 0) > (int) ($this->metadata['pages_read'] ?? 0);
    }
}
