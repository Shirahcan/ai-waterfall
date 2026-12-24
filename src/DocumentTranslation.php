<?php

namespace Shirahcan\AiClient;

/** One document translation as ai-service reports it (1.99.0; plan document-tools-2026-12-21). */
final class DocumentTranslation
{
    public const QUEUED = 'queued';

    public const WORKING = 'working';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /**
     * @param  array<string, mixed>  $metadata  rewritten, rewritten_because (scan|overflow), overflow_blocks, needs_review, ...
     */
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly ?string $target = null,
        public readonly ?string $sourceLanguage = null,
        public readonly array $metadata = [],
        public readonly ?string $error = null,
        public readonly bool $cached = false,
    ) {}

    public static function fromAnswer(array $a): self
    {
        return new self((string) ($a['id'] ?? ''), (string) ($a['status'] ?? self::FAILED),
            isset($a['target']) ? (string) $a['target'] : null,
            isset($a['source_language']) ? (string) $a['source_language'] : null, (array) ($a['metadata'] ?? []),
            isset($a['error']) ? (string) $a['error'] : null, (bool) ($a['cached'] ?? false));
    }

    public function isReady(): bool
    {
        return $this->status === self::READY;
    }

    public function isFailed(): bool
    {
        return $this->status === self::FAILED;
    }

    public function isPending(): bool
    {
        return in_array($this->status, [self::QUEUED, self::WORKING], true);
    }

    /** The original was a scan (or overflowed) and was rewritten into a clean template: the layout is ours. */
    public function wasRewritten(): bool
    {
        return (bool) ($this->metadata['rewritten'] ?? false);
    }

    /** A scan drawn again as the page it is (1.112.0), rather than set in a clean template. */
    public function keptItsLook(): bool
    {
        return ($this->metadata['rewritten_as'] ?? null) === 'page';
    }

    /** A partly legible scan: a person should read it against the original before relying on it. */
    public function needsReview(): bool
    {
        return (bool) ($this->metadata['needs_review'] ?? false);
    }
}
