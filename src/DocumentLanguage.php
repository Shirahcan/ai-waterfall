<?php

namespace Shirahcan\AiClient;

/** One document language check as ai-service reports it (1.98.0; plan document-tools-2026-12-21). */
final class DocumentLanguage
{
    public const QUEUED = 'queued';

    public const WORKING = 'working';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /**
     * @param  ?string  $language  ISO 639-1 ("fr", "ar"), or null when ready but it could not be told (blank, too little text)
     * @param  ?string  $source  text (read from the file, no AI), scan or image (one page read by the AI), blank
     */
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly ?string $language = null,
        public readonly float $confidence = 0.0,
        public readonly ?string $source = null,
        public readonly ?string $error = null,
        public readonly bool $cached = false,
    ) {}

    public static function fromAnswer(array $a): self
    {
        return new self((string) ($a['id'] ?? ''), (string) ($a['status'] ?? self::FAILED),
            isset($a['language']) && is_string($a['language']) ? $a['language'] : null, (float) ($a['confidence'] ?? 0),
            isset($a['source']) ? (string) $a['source'] : null, isset($a['error']) ? (string) $a['error'] : null,
            (bool) ($a['cached'] ?? false));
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

    /** Ready, with a language that is NOT the reader's: the moment to offer "View in <language>". */
    public function differsFrom(string $readerLanguage): bool
    {
        return $this->isReady() && $this->language !== null
            && $this->language !== strtolower(substr(trim($readerLanguage), 0, 2));
    }
}
