<?php

namespace Shirahcan\AiClient\Laravel\DocumentFacts;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Shirahcan\AiClient\DocumentRead;
use Shirahcan\AiClient\DocumentValue;

/**
 * What was read out of each document, where, and what a person said about it: the shared store (1.118.0), drawn by
 * ai-ui's `DocumentFacts`.
 *
 * ⚠ A PERSON'S ANSWER IS NEVER REPLACED: a later read changes what the page is said to show, not what they decided.
 * ⚠ A fact with no value was NOT FOUND, which is a question for a person and never "fine".
 */
final class DocumentFacts
{
    public const TABLE = 'ai_document_facts';

    /** A person looked, and what was read is right. */
    public const CONFIRMED = 'confirmed';

    /** A person gave another value, or said there is none (`value` null). */
    public const CORRECTED = 'corrected';

    /** Is this fact a date? By its name, as every shared set names them (`expiry_date`, `date_of_birth`). */
    public static function isDate(string $key): bool
    {
        return preg_match('/(^|_)date(_|$)/', $key) === 1;
    }

    /** Keep a finished read. A failed or unfinished one changes nothing. */
    public function remember(string $ref, DocumentRead $read): void
    {
        if (! $read->isReady() || $read->values === []) {
            return;
        }
        $rows = [];
        foreach ($read->values as $key => $value) {
            $rows[] = ['document_ref' => $ref, 'fact_key' => (string) $key,
                'was_read' => $value === null ? null : Crypt::encryptString((string) json_encode(self::asRead($value), JSON_UNESCAPED_UNICODE)),
                'to_check' => (bool) $value?->needsALook(), 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table(self::TABLE)->upsert($rows, ['document_ref', 'fact_key'], ['was_read', 'to_check', 'updated_at']);
    }

    /**
     * Everything known about one document, in the order it was asked for.
     *
     * @return list<array{key: string, kind: string, value: mixed, read: ?array{value: mixed, page: ?int, words: string, or: ?string, printed: mixed}, to_check: bool, decision: ?string, decided_by: ?string, decided_at: ?string}>
     */
    public function of(string $ref): array
    {
        return DB::table(self::TABLE)->where('document_ref', $ref)->orderBy('id')->get()->map(function ($row) {
            $read = self::open($row->was_read);

            return ['key' => (string) $row->fact_key, 'kind' => self::isDate((string) $row->fact_key) ? 'date' : 'text',
                'value' => $row->decision === null ? ($read['value'] ?? null) : (self::open($row->decided)['value'] ?? null),
                'read' => $read, 'to_check' => $row->decision === null && (bool) $row->to_check,
                'decision' => $row->decision, 'decided_by' => $row->decided_by, 'decided_at' => $row->decided_at];
        })->all();
    }

    /**
     * How many facts of each document wait for a person's look, for a badge on a list: one query, no words opened.
     *
     * @param  list<string>  $refs
     * @param  list<string>  $keys  only these facts; every fact when empty
     * @return array<string, int> by ref; a document with none is absent
     */
    public function toCheck(array $refs, array $keys = []): array
    {
        return $refs === [] ? [] : DB::table(self::TABLE)->whereIn('document_ref', $refs)->whereNull('decision')->where('to_check', true)
            ->when($keys !== [], fn ($q) => $q->whereIn('fact_key', $keys))
            ->groupBy('document_ref')->selectRaw('document_ref, count(*) as n')->pluck('n', 'document_ref')->map(fn ($n) => (int) $n)->all();
    }

    /**
     * Which of these documents anything was read from or decided about. One query.
     *
     * @param  list<string>  $refs
     * @return list<string>
     */
    public function known(array $refs): array
    {
        return $refs === [] ? [] : DB::table(self::TABLE)->whereIn('document_ref', $refs)->distinct()->pluck('document_ref')->all();
    }

    /** Has a person already said what this fact is, or that there is none? A read must not write over that. */
    public function isDecided(string $ref, string $key): bool
    {
        return DB::table(self::TABLE)->where('document_ref', $ref)->where('fact_key', $key)->whereNotNull('decision')->exists();
    }

    /**
     * What a person says this fact is; null when the document has none. The same value as was read confirms it, so a
     * person can only ever confirm what they saw.
     *
     * @return string|null  CONFIRMED or CORRECTED; null when nothing is known about that fact of that document
     */
    public function decide(string $ref, string $key, mixed $value, string $person): ?string
    {
        return DB::transaction(function () use ($ref, $key, $value, $person) {
            $row = DB::table(self::TABLE)->where('document_ref', $ref)->where('fact_key', $key)->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            $read = self::open($row->was_read);
            $same = $read !== null && $value !== null && self::plain($read['value']) === self::plain($value);
            $decision = $same ? self::CONFIRMED : self::CORRECTED;
            DB::table(self::TABLE)->where('id', $row->id)->update(['decision' => $decision,
                'decided' => Crypt::encryptString((string) json_encode(['value' => $same ? $read['value'] : $value], JSON_UNESCAPED_UNICODE)),
                'decided_by' => $person, 'decided_at' => now(), 'updated_at' => now()]);

            return $decision;
        });
    }

    /** A document replaced under its ref, or deleted: what the old file said must not describe the new one. */
    public function forget(string $ref): void
    {
        DB::table(self::TABLE)->where('document_ref', $ref)->delete();
    }

    /** @return array{value: mixed, page: ?int, words: string, or: ?string, printed: mixed} */
    private static function asRead(DocumentValue $v): array
    {
        return ['value' => $v->value, 'page' => $v->page, 'words' => $v->words, 'or' => $v->or, 'printed' => $v->printed];
    }

    private static function plain(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : (string) json_encode($value);
    }

    /** @return array<string, mixed>|null */
    private static function open(?string $kept): ?array
    {
        return $kept === null ? null : json_decode(Crypt::decryptString($kept), true);
    }
}
