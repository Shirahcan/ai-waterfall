<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

use Illuminate\Support\Facades\Cache;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\DocumentTranslation;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;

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
 * 1.107.0 (plan view-in-any-language-2026-12-22): `state()` gives a viewer the whole picture (this document is in ...,
 * view in ...), and a person can correct the language, correct a passage, undo it, or report a problem.
 *
 * ai-service keeps the translated RESULT against the file's content hash, so this only remembers which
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
        private TranslationNotes $notes,
        private ReaderLanguages $readers,
    ) {}

    /**
     * Everything the viewer draws (1.107.0): what the document is in, what this reader may view it in (likely first, the
     * document's own language never), and where the translation in `target` stands. No AI here.
     *
     * `$target` null: the reader has not picked yet, so their likely language is the one reported on; a translation
     * somebody already made in it shows at once.
     *
     * @param  list<?string>  $likely  what the product knows of the reader's languages, likeliest first
     * @return array{offer: string, language: ?string, language_name: ?string, language_corrected: bool, languages: list<array<string, mixed>>, target: ?string, translation: ?array<string, mixed>}
     */
    public function state(string $ref, string $reader, array $likely = [], ?string $target = null): array
    {
        $kept = $this->languages->for($ref);
        $offer = match (true) {
            $kept === null, $kept->status === StoredLanguage::FAILED => self::OFFER_CHECK,
            $kept->status === StoredLanguage::PENDING => self::OFFER_CHECKING,
            default => self::OFFER_VIEW,
        };
        $language = $offer === self::OFFER_VIEW ? $kept->language : null;
        $choices = Languages::choices($language, [$this->readers->last($reader), ...$likely]);
        $codes = array_column($choices, 'code');
        $target = in_array($target, $codes, true) ? $target : ($codes[0] ?? null);
        $translation = $offer === self::OFFER_VIEW && $target !== null ? $this->known($ref, $target) : null;

        return [
            'offer' => $offer,
            'language' => $language,
            'language_name' => $language !== null ? Languages::name($language) : null,
            'language_corrected' => $kept?->isCorrected() ?? false,
            'languages' => $choices,
            'document_languages' => Languages::all(),
            'target' => $target,
            'translation' => $translation === null ? null : self::describe($translation),
        ];
    }

    /** The reader picked a language: remembered as theirs, and the translation starts (or is found). */
    public function choose(string $ref, string $reader, string $target): DocumentTranslation
    {
        $this->readers->chose($reader, $target);

        return $this->start($ref, $target);
    }

    /** A person says what the document is in. The next translation is made, and labelled, from that language. */
    public function correctLanguage(string $ref, string $language, ?string $by): bool
    {
        return $this->languages->correct($ref, $language, $by);
    }

    /**
     * Each piece of the original beside its translation, or null while there is none to check.
     *
     * @return ?list<array{original: string, text: string, first_text: string, corrected: bool}>
     */
    public function passages(string $ref, string $target): ?array
    {
        $id = Cache::get($this->key($ref, $target));

        return is_string($id) && $id !== '' ? $this->ai->documents()->translationPassages($id) : null;
    }

    /** This passage should read so. Laid out again with no AI; everyone who opens the document sees it. */
    public function correctPassage(string $ref, string $target, string $original, string $text, ?string $by): DocumentTranslation
    {
        $this->notes->correct($ref, $target, $original, $text, $by);

        return $this->start($ref, $target);
    }

    /** Back to the machine's own wording. */
    public function undoPassage(string $ref, string $target, string $original): DocumentTranslation
    {
        $this->notes->undo($ref, $target, $original);

        return $this->start($ref, $target);
    }

    /** Something is wrong that the reader does not correct themselves: the product's listener takes it to its team. */
    public function report(string $ref, string $target, string $note, ?string $by): void
    {
        $id = $this->notes->report($ref, $target, $note, $by);
        event(new TranslationReported($ref, $target, $this->languages->for($ref)?->language, $note, $by, $id));
    }

    /** @return array<string, mixed> one shape for every product's viewer */
    private static function describe(DocumentTranslation $t): array
    {
        return [
            'status' => $t->status,
            // Changes whenever the file does, so a viewer knows to load it again after a correction.
            'version' => substr(sha1($t->id), 0, 12),
            'source_language' => $t->sourceLanguage,
            'rewritten' => $t->wasRewritten(),
            'needs_review' => $t->needsReview(),
            'corrections' => (int) ($t->metadata['corrections_applied'] ?? 0),
            'corrections_unplaced' => (int) ($t->metadata['corrections_unplaced'] ?? 0),
            'error' => $t->isFailed() ? ($t->error ?: 'The translation failed.') : null,
        ];
    }

    /** A translation started before, or null (never started, or ai-service cleared it since). */
    private function known(string $ref, string $target): ?DocumentTranslation
    {
        try {
            return $this->status($ref, $target);
        } catch (AiRequestRefusedException $e) {
            if ($e->status !== 404) {
                throw $e;
            }
            Cache::forget($this->key($ref, $target));

            return null;
        }
    }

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
        $corrections = array_map(fn ($c) => ['original' => $c['original'], 'text' => $c['text']], $this->notes->corrections($ref, $target));
        $translation = $this->ai->documents()->translate($file['bytes'], $file['name'], $target,
            $from?->isReady() ? $from->language : null, $corrections,
            (bool) config('ai-client.document_languages.scans_keep_their_look', false));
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

    /**
     * One entry per wording: a correction, an undo or a corrected language is a different file, so the page made
     * before it can never be served as the page made after it. ("v2": pages from before 1.107.0 keep no passages.)
     */
    private function key(string $ref, string $target): string
    {
        $kept = $this->languages->for($ref);
        $corrections = $this->notes->corrections($ref, $target);
        $said = ($kept?->isCorrected() ? $kept->language : '').($corrections === [] ? '' : json_encode($corrections));

        return 'ai-doc-translation:v2:'.sha1($ref).':'.$target.($said === '' ? '' : ':'.sha1($said));
    }
}
