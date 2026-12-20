<?php

namespace Shirahcan\AiClient;

/** One document anonymization as ai-service reports it (1.95.0). */
final class Anonymization
{
    public const QUEUED = 'queued';

    public const WORKING = 'working';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /**
     * @param  array<string, mixed>  $metadata  file_type, is_scanned, rewritten, tiers_used, redaction_count, warnings...
     * @param  list<array<string, mixed>>|null  $audit  original -> replacement map, only when asked for at upload
     */
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly array $metadata = [],
        public readonly ?string $error = null,
        public readonly ?array $audit = null,
        public readonly bool $cached = false,
    ) {}

    public static function fromAnswer(array $a): self
    {
        return new self((string) ($a['id'] ?? ''), (string) ($a['status'] ?? self::FAILED), (array) ($a['metadata'] ?? []),
            isset($a['error']) ? (string) $a['error'] : null, isset($a['audit']) ? (array) $a['audit'] : null, (bool) ($a['cached'] ?? false));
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

    /** A person should look before anyone else sees it: image-only pages, a partly legible scan, an OCR fallback. */
    public function needsReview(): bool
    {
        return (bool) ($this->metadata['needs_review'] ?? false);
    }

    /** The document was a scan or a photo and was rewritten into a template (its layout is ours, not the original). */
    public function wasRewritten(): bool
    {
        return (bool) ($this->metadata['rewritten'] ?? false);
    }
}
