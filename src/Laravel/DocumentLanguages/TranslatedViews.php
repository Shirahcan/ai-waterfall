<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

use Illuminate\Support\Facades\Cache;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\DocumentTranslation;

/**
 * The shared "view this document in my language" flow (1.101.0, plan document-tools-2026-12-21 phase 07b1).
 *
 * Owner 2026-12-21: "this is shared infra". Portify's "View in English" and MployNow's "View in <your language>" are
 * the same four steps, so they live here once: decide the offer, start a translation, poll it, serve the file. Each
 * product keeps only WHO may see a document and the route.
 *
 * ⚠ A WORKING TRANSLATION, NEVER A CERTIFIED ONE. The file is for reading on screen; a product must label it and never
 * let it be attached to a slot or a submission (IRCC needs a certified translation with the translator's affidavit).
 *
 * No table: ai-service keeps the translated RESULT against the file's content hash, so this only remembers which
 * translation belongs to a ref and a reader language. A lost entry costs one re-upload and returns the cached result.
 *
 * WHICH AI JUSTIFICATION: a user asked (clicked "View in ..." or "Check the language"). Nothing runs on its own.
 */
class TranslatedViews
{
    public const OFFER_NONE = 'none';

    public const OFFER_VIEW = 'view';

    /** Never checked, or the check failed: the reader may ask for one. */
    public const OFFER_CHECK = 'check';

    /** A check is under way. */
    public const OFFER_CHECKING = 'checking';

    public const REMEMBER_DAYS = 30;

    public function __construct(
        private AiClient $ai,
        private DocumentLanguages $languages,
        private DocumentLanguageSource $source,
    ) {}

    /** @return array{offer: string, language: ?string} */
    public function offer(string $ref, string $readerLanguage): array
    {
        $kept = $this->languages->for($ref);
        if ($kept === null || $kept->status === StoredLanguage::FAILED) {
            return ['offer' => self::OFFER_CHECK, 'language' => null];
        }
        if ($kept->status === StoredLanguage::PENDING) {
            return ['offer' => self::OFFER_CHECKING, 'language' => null];
        }

        return ['offer' => $kept->differsFrom($readerLanguage) ? self::OFFER_VIEW : self::OFFER_NONE, 'language' => $kept->language];
    }

    /** The reader asked to check a document nobody checked yet (or whose check failed). */
    public function check(string $ref): void
    {
        if ($this->languages->for($ref)?->isReady()) {
            return;
        }
        $this->languages->queued($ref);
        DetectDocumentLanguageJob::dispatch($ref);
    }

    /**
     * Starts (or finds) the translation of a ref for a reader language. A translation already under way or ready is
     * returned as it is, so two clicks never pay twice.
     */
    public function start(string $ref, string $readerLanguage): DocumentTranslation
    {
        $target = DocumentLanguages::normalise($readerLanguage) ?? 'en';
        try {
            $known = $this->status($ref, $target);
        } catch (\Throwable) {
            // ai-service no longer knows that id (it was cleared): a fresh request returns its cached result at once.
            $known = null;
        }
        if ($known !== null && ! $known->isFailed()) {
            return $known;
        }
        $file = $this->source->bytes($ref);
        if ($file === null) {
            return new DocumentTranslation('', DocumentTranslation::FAILED, $target, error: 'The file could not be fetched.');
        }
        $from = $this->languages->for($ref);
        $translation = $this->ai->documents()->translate($file['bytes'], $file['name'], $target, $from?->isReady() ? $from->language : null);
        if ($translation->id !== '') {
            Cache::put($this->key($ref, $target), $translation->id, now()->addDays(self::REMEMBER_DAYS));
        }

        return $translation;
    }

    /** Null when no translation was started for this ref and reader language. */
    public function status(string $ref, string $readerLanguage): ?DocumentTranslation
    {
        $target = DocumentLanguages::normalise($readerLanguage) ?? 'en';
        $id = Cache::get($this->key($ref, $target));

        return is_string($id) && $id !== '' ? $this->ai->documents()->translationStatus($id) : null;
    }

    /**
     * The translated document laid out as PDF pages, so every viewer shows the same thing. Null when nothing is ready.
     *
     * @return ?array{bytes: string, content_type: string, filename: ?string}
     */
    public function file(string $ref, string $readerLanguage): ?array
    {
        $target = DocumentLanguages::normalise($readerLanguage) ?? 'en';
        $id = Cache::get($this->key($ref, $target));
        if (! is_string($id) || $id === '') {
            return null;
        }

        return $this->ai->documents()->translationFile($id, true);
    }

    private function key(string $ref, string $target): string
    {
        return 'ai-doc-translation:'.sha1($ref).':'.$target;
    }
}
