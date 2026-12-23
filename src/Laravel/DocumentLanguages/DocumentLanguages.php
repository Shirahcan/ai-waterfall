<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

use Illuminate\Support\Facades\DB;

/**
 * The shared per-document language store (1.100.0, plan document-tools-2026-12-21 phase 07a1).
 *
 * Owner 2026-12-21: "this is shared infra - shared across the different products". Portify and MployNow each keep
 * their documents' languages in THIS table (published into their own database), written by THIS code, so the two
 * products can never disagree about what "checked" means or how a code is spelled.
 *
 * ⚠ NO ROW MEANS "NOT CHECKED", NEVER ENGLISH. A reader is only offered a translation for a READY row whose language
 * differs from theirs, so an unchecked document offers nothing rather than something wrong.
 */
class DocumentLanguages
{
    public const TABLE = 'ai_document_languages';

    /**
     * One spelling for every product: ISO 639-1 lower case ("fr-CA" and "FR" are both "fr"), or null for anything
     * that is not a language code.
     */
    public static function normalise(?string $code): ?string
    {
        $code = strtolower(trim((string) $code));
        $code = preg_split('/[-_]/', $code)[0] ?? '';

        return preg_match('/^[a-z]{2,3}$/', $code) === 1 ? $code : null;
    }

    /** A product's own upload read already told the language: kept as ready, no second AI call. */
    public function remember(string $ref, ?string $language, float $confidence = 0.0, string $source = StoredLanguage::SOURCE_READ): void
    {
        if ($this->for($ref)?->isCorrected()) {
            return;   // a person's word stands; a replaced file is forget()-ed first
        }
        $this->write($ref, [
            'status' => StoredLanguage::READY,
            'language' => self::normalise($language),
            'confidence' => max(0.0, min(1.0, $confidence)),
            'source' => $source,
            'check_id' => null,
            'error' => null,
            'checked_at' => now(),
        ]);
    }

    /**
     * A person says which language the document is in (1.107.0). Kept over any later check; what was detected stays
     * beside it. False for something that is not a language code.
     */
    public function correct(string $ref, string $language, ?string $by): bool
    {
        $code = self::normalise($language);
        if ($code === null) {
            return false;
        }
        $kept = $this->for($ref);
        $this->write($ref, [
            'status' => StoredLanguage::READY,
            'language' => $code,
            'confidence' => 1.0,
            'source' => StoredLanguage::SOURCE_PERSON,
            'check_id' => null,
            'error' => null,
            'checked_at' => now(),
            'detected_language' => $kept?->isCorrected() ? $kept->detectedLanguage : $kept?->language,
            'corrected_by' => $by,
            'corrected_at' => now(),
        ]);

        return true;
    }

    /** A pending row untouched this long belongs to a job that died: the backfill may queue it again. */
    public const STALE_PENDING_MINUTES = 60;

    /** A check was queued here and not yet handed over: a second backfill run before the job runs skips it. */
    public function queued(string $ref): void
    {
        $this->write($ref, ['status' => StoredLanguage::PENDING, 'check_id' => null, 'error' => null]);
    }

    /** A check was handed to ai-service; its id is kept so a later run polls it rather than paying for a second one. */
    public function pending(string $ref, string $checkId): void
    {
        $this->write($ref, ['status' => StoredLanguage::PENDING, 'check_id' => $checkId, 'error' => null]);
    }

    /** The check could not be made. Counted, so the backfill can stop retrying a file that never reads. */
    public function failed(string $ref, string $reason): void
    {
        $attempts = (int) (DB::table(self::TABLE)->where('document_ref', $ref)->value('attempts') ?? 0);
        $this->write($ref, [
            'status' => StoredLanguage::FAILED,
            'check_id' => null,
            'error' => mb_substr($reason, 0, 255),
            'attempts' => $attempts + 1,
        ]);
    }

    public function for(string $ref): ?StoredLanguage
    {
        $row = DB::table(self::TABLE)->where('document_ref', $ref)->first();

        return $row === null ? null : new StoredLanguage(
            (string) $row->document_ref, (string) $row->status,
            $row->language !== null ? (string) $row->language : null, (float) $row->confidence,
            $row->source !== null ? (string) $row->source : null, $row->error !== null ? (string) $row->error : null,
            (int) $row->attempts, $row->checked_at !== null ? (string) $row->checked_at : null,
            $row->check_id !== null ? (string) $row->check_id : null,
            // isset: a product that has not run the 1.107.0 migration yet has no such columns.
            isset($row->detected_language) ? (string) $row->detected_language : null,
            isset($row->corrected_by) ? (string) $row->corrected_by : null,
        );
    }

    /** A document replaced or deleted: its old answer must not describe the new file. */
    public function forget(string $ref): void
    {
        DB::table(self::TABLE)->where('document_ref', $ref)->delete();
    }

    /**
     * Of these refs, the ones still to check: no row, failed fewer than $maxAttempts times, or pending so long its job
     * must have died. A fresh pending row is left alone; its own job is on it.
     *
     * @param  list<string>  $refs
     * @return list<string>
     */
    public function unchecked(array $refs, int $maxAttempts = 3): array
    {
        if ($refs === []) {
            return [];
        }
        $staleBefore = now()->subMinutes(self::STALE_PENDING_MINUTES);
        $done = DB::table(self::TABLE)->whereIn('document_ref', $refs)
            ->where(fn ($q) => $q->where('status', StoredLanguage::READY)
                ->orWhere(fn ($p) => $p->where('status', StoredLanguage::PENDING)->where('updated_at', '>=', $staleBefore))
                ->orWhere('attempts', '>=', $maxAttempts))
            ->pluck('document_ref')->map(fn ($r) => (string) $r)->all();

        return array_values(array_diff($refs, $done));
    }

    /**
     * Of these refs, the ones told from their own text before $before (1.107.3): the detector then read only a
     * document's first 80 characters, so both its "unknown" and some of its answers were wrong. A person's word, an AI
     * read and a scan are never among them.
     *
     * @param  list<string>  $refs
     * @return list<string>
     */
    public function toldFromTextBefore(array $refs, \DateTimeInterface $before): array
    {
        return $refs === [] ? [] : $this->fromTextBefore($before)->whereIn('document_ref', $refs)
            ->pluck('document_ref')->map(fn ($r) => (string) $r)->values()->all();
    }

    /** Set one of those to be checked again. False when it no longer is one, e.g. a person answered meanwhile. */
    public function recheck(string $ref, \DateTimeInterface $before): bool
    {
        return $this->fromTextBefore($before)->where('document_ref', $ref)->update([
            'status' => StoredLanguage::PENDING, 'check_id' => null, 'error' => null, 'updated_at' => now(),
        ]) > 0;
    }

    private function fromTextBefore(\DateTimeInterface $before): \Illuminate\Database\Query\Builder
    {
        return DB::table(self::TABLE)->where('status', StoredLanguage::READY)->where('source', StoredLanguage::SOURCE_TEXT)
            ->where('checked_at', '<', $before);
    }

    /** @param  array<string, mixed>  $values */
    private function write(string $ref, array $values): void
    {
        $now = now();
        $exists = DB::table(self::TABLE)->where('document_ref', $ref)->exists();
        if ($exists) {
            DB::table(self::TABLE)->where('document_ref', $ref)->update($values + ['updated_at' => $now]);

            return;
        }
        DB::table(self::TABLE)->insert($values + [
            'document_ref' => $ref, 'confidence' => 0, 'attempts' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
