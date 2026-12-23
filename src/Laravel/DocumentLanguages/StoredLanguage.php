<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

/** One document's language as the shared store holds it (1.100.0, document-tools 07a1). */
final class StoredLanguage
{
    public const PENDING = 'pending';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /** The product's own AI read of the upload carried it (no second AI call). */
    public const SOURCE_READ = 'read';

    /** ai-service told it from the file's own text, with no AI. */
    public const SOURCE_TEXT = 'text';

    /** A person set it (1.107.0). */
    public const SOURCE_PERSON = 'person';

    /**
     * @param  ?string  $language  ISO 639-1, or null when checked but it could not be told (blank, too little text)
     * @param  ?string  $source  read, text, scan, image or blank
     */
    public function __construct(
        public readonly string $ref,
        public readonly string $status,
        public readonly ?string $language,
        public readonly float $confidence,
        public readonly ?string $source,
        public readonly ?string $error,
        public readonly int $attempts,
        public readonly ?string $checkedAt,
        public readonly ?string $checkId = null,
        /** What the check said, kept when a person set another language (1.107.0). */
        public readonly ?string $detectedLanguage = null,
        public readonly ?string $correctedBy = null,
    ) {}

    /** A person said which language this is: their word stands over any later check. */
    public function isCorrected(): bool
    {
        return $this->source === self::SOURCE_PERSON;
    }

    public function isReady(): bool
    {
        return $this->status === self::READY;
    }

    /** Ready, with a language that is NOT the reader's: the moment to offer a working translation. */
    public function differsFrom(string $readerLanguage): bool
    {
        return $this->isReady() && $this->language !== null
            && $this->language !== DocumentLanguages::normalise($readerLanguage);
    }
}
