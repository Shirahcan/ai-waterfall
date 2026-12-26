<?php

namespace Shirahcan\AiClient\Laravel\DocumentSearch;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Shirahcan\AiClient\DocumentWords;

/**
 * Each document's own words, page by page, encrypted. One row a document, under the product's own key for the file.
 *
 * ⚠ NO ROW MEANS "NOT READ YET", never "has no such words". `forget()` when a file is deleted or replaced under its ref: a
 * reading still under way then has nowhere to write, so the old file's words cannot land on the new one.
 */
final class DocumentTexts
{
    public const TABLE = 'ai_document_texts';

    public const READING = 'reading';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /** Damaged, locked, or no document at all: never tried again. */
    public const UNREADABLE = 'unreadable';

    /** A reading that wrote nothing for this long died with its worker. */
    public const STALE_MINUTES = 60;

    /** A failed file, or one with pages nobody could read, is tried again after this long, a few times. */
    public const AGAIN_AFTER_MINUTES = 10;

    public const ATTEMPTS = 3;

    /**
     * Take the reading of a document on. Null when it is read, being read, or not worth another try, so two people
     * searching at once never read a file twice.
     */
    public function begin(string $ref, bool $withAi = true): ?string
    {
        $reading = (string) Str::uuid();
        $values = ['status' => self::READING, 'reading' => $reading, 'with_ai' => $withAi, 'updated_at' => now()];
        if (DB::table(self::TABLE)->insertOrIgnore($values + ['document_ref' => $ref, 'attempts' => 1, 'created_at' => now()]) === 1) {
            return $reading;
        }
        $taken = DB::table(self::TABLE)->where('document_ref', $ref)->where(fn ($q) => $q
            // Read while AI was off, and it may be used now.
            ->when($withAi, fn ($q) => $q->orWhere(fn ($q) => $q->where('with_ai', false)->where('unread', '>', 0)->where('status', self::READY)))
            ->orWhere(fn ($q) => $q->where('attempts', '<', self::ATTEMPTS)->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', self::READING)->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES)))
                ->orWhere(fn ($q) => $q->where('updated_at', '<', now()->subMinutes(self::AGAIN_AFTER_MINUTES))->where(fn ($q) => $q
                    ->where('status', self::FAILED)
                    ->when($withAi, fn ($q) => $q->orWhere(fn ($q) => $q->where('status', self::READY)->where('unread', '>', 0))))))))
            ->update($values + ['attempts' => DB::raw('attempts + 1')]);

        return $taken === 1 ? $reading : null;
    }

    /** Is this reading still the one that may write? */
    public function isCurrent(string $ref, string $reading): bool
    {
        return $this->mine($ref, $reading)->exists();
    }

    /** Still at it: a long scan is not mistaken for a dead one. */
    public function touch(string $ref, string $reading): void
    {
        $this->mine($ref, $reading)->update(['updated_at' => now()]);
    }

    public function keep(string $ref, string $reading, DocumentWords $words): void
    {
        $this->mine($ref, $reading)->update(['status' => self::READY, 'error' => null, 'unread' => $words->unread(), 'reading' => null,
            'words' => Crypt::encryptString((string) gzcompress((string) json_encode($words->pages, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))),
            'updated_at' => now()]);
    }

    /** A second look that failed leaves the words of the first where they are. */
    public function fail(string $ref, string $reading, string $why, bool $forGood = false): void
    {
        $row = $this->mine($ref, $reading)->first(['words']);
        if ($row !== null) {
            $this->mine($ref, $reading)->update(['status' => $row->words !== null ? self::READY : ($forGood ? self::UNREADABLE : self::FAILED),
                'error' => mb_substr($why, 0, 255), 'reading' => null, 'updated_at' => now()]);
        }
    }

    /** A document deleted, or replaced under the same ref. */
    public function forget(string $ref): void
    {
        DB::table(self::TABLE)->where('document_ref', $ref)->delete();
    }

    /** The same file under another ref: its words come along, and nothing is read twice. */
    public function copy(string $from, string $to): void
    {
        $row = DB::table(self::TABLE)->where('document_ref', $from)->where('status', self::READY)->first();
        if ($row !== null) {
            DB::table(self::TABLE)->insertOrIgnore(['document_ref' => $to, 'status' => self::READY, 'words' => $row->words, 'unread' => $row->unread,
                'with_ai' => $row->with_ai, 'attempts' => $row->attempts, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * How each of these stands, no words opened. One with none is absent.
     *
     * @param  list<string>  $refs
     * @return array<string, array{status: string, unread: int, has_words: bool, error: ?string}>
     */
    public function standing(array $refs): array
    {
        $out = [];
        foreach (array_chunk($refs, 500) as $some) {
            foreach (DB::table(self::TABLE)->whereIn('document_ref', $some)
                ->selectRaw('document_ref, status, unread, error, words is not null as has_words')->get() as $row) {
                $out[(string) $row->document_ref] = ['status' => (string) $row->status, 'unread' => (int) $row->unread,
                    'has_words' => (bool) $row->has_words, 'error' => $row->error];
            }
        }

        return $out;
    }

    /**
     * The words themselves, one document at a time, so a big case never sits in memory whole.
     *
     * @param  list<string>  $refs
     * @return \Generator<string, list<array{page: int, text: string, read: string}>>
     */
    public function pages(array $refs): \Generator
    {
        foreach ($refs as $ref) {
            $kept = DB::table(self::TABLE)->where('document_ref', $ref)->value('words');
            if ($kept !== null) {
                yield $ref => (array) json_decode((string) gzuncompress(Crypt::decryptString($kept)), true);
            }
        }
    }

    private function mine(string $ref, string $reading): \Illuminate\Database\Query\Builder
    {
        return DB::table(self::TABLE)->where('document_ref', $ref)->where('reading', $reading);
    }
}
