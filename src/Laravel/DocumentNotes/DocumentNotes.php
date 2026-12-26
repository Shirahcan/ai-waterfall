<?php

namespace Shirahcan\AiClient\Laravel\DocumentNotes;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Notes on a page: the shared store (1.121.0), drawn by ai-ui's `DocumentNotes`.
 *
 * ⚠ THE FILE IS NEVER CHANGED. A note is a row beside it.
 * ⚠ A NOTE IS THE TEAM'S UNTIL IT IS SENT, and what the team said under it before then stays theirs after.
 */
final class DocumentNotes
{
    public const TABLE = 'ai_document_notes';

    public const ANSWERS = 'ai_document_note_answers';

    /**
     * Every note on one document, in reading order, with its answers. `$team` false: only what was sent.
     *
     * @return list<array<string, mixed>>
     */
    public function of(string $ref, bool $team): array
    {
        $notes = DB::table(self::TABLE)->where('document_ref', $ref)->when(! $team, fn ($q) => $q->whereNotNull('sent_at'))
            ->orderBy('page')->orderBy('y')->orderBy('x')->orderBy('id')->get();
        $answers = DB::table(self::ANSWERS)->whereIn('note_id', $notes->pluck('id'))->when(! $team, fn ($q) => $q->where('team_only', false))
            ->orderBy('id')->get()->groupBy('note_id');

        return $notes->map(fn ($n) => [
            'id' => $n->id, 'page' => (int) $n->page, 'x' => (float) $n->x, 'y' => (float) $n->y,
            'w' => $n->w === null ? null : (float) $n->w, 'h' => $n->h === null ? null : (float) $n->h,
            'text' => Crypt::decryptString($n->body), 'by' => $n->written_by, 'by_team' => (bool) $n->by_team, 'at' => $n->created_at,
            'sent_at' => $n->sent_at, 'done_at' => $n->done_at, 'done_by' => $n->done_by,
            'answers' => $answers->get($n->id, collect())->map(fn ($a) => ['id' => $a->id, 'text' => Crypt::decryptString($a->body),
                'by' => $a->written_by, 'by_team' => (bool) $a->by_team, 'team_only' => (bool) $a->team_only, 'at' => $a->created_at])->values()->all(),
        ])->values()->all();
    }

    /**
     * How many notes on each document are still open, for a badge on a list. One query, no words opened.
     *
     * @param  list<string>  $refs
     * @return array<string, int> by ref; a document with none is absent
     */
    public function open(array $refs, bool $team): array
    {
        return array_filter(array_map(fn (array $t) => $t['open'], $this->tally($refs, $team)));
    }

    /**
     * The same with the finished ones counted too, so a list can still offer to read them (1.123.0).
     *
     * @param  list<string>  $refs
     * @return array<string, array{open: int, all: int}> by ref; a document with none is absent
     */
    public function tally(array $refs, bool $team): array
    {
        return $refs === [] ? [] : DB::table(self::TABLE)->whereIn('document_ref', $refs)
            ->when(! $team, fn ($q) => $q->whereNotNull('sent_at'))->groupBy('document_ref')
            ->selectRaw('document_ref, count(*) as every, sum(case when done_at is null then 1 else 0 end) as waiting')->get()
            ->mapWithKeys(fn ($r) => [$r->document_ref => ['open' => (int) $r->waiting, 'all' => (int) $r->every]])->all();
    }

    /** @param  array{page: int, x: float, y: float, w?: ?float, h?: ?float}  $place */
    public function add(string $ref, array $place, string $text, string $person, bool $team = true): string
    {
        $id = (string) Str::ulid();
        DB::table(self::TABLE)->insert(['id' => $id, 'document_ref' => $ref, 'page' => $place['page'], 'x' => $place['x'], 'y' => $place['y'],
            'w' => $place['w'] ?? null, 'h' => $place['h'] ?? null, 'body' => Crypt::encryptString($text), 'written_by' => $person,
            'by_team' => $team, 'sent_at' => null, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** The one note, if it is on this document and this side may see it. */
    public function find(string $ref, string $id, bool $team): ?object
    {
        return DB::table(self::TABLE)->where('document_ref', $ref)->where('id', $id)
            ->when(! $team, fn ($q) => $q->whereNotNull('sent_at'))->first();
    }

    /** New words, only while it is private: what somebody was sent does not change under them. */
    public function reword(string $ref, string $id, string $text): bool
    {
        return DB::table(self::TABLE)->where('document_ref', $ref)->where('id', $id)->whereNull('sent_at')
            ->update(['body' => Crypt::encryptString($text), 'updated_at' => now()]) === 1;
    }

    /**
     * Send these private notes, or every open one there is.
     *
     * @param  list<string>|null  $ids
     * @return list<string> the ones sent now
     */
    public function send(string $ref, string $person, ?array $ids = null): array
    {
        return DB::transaction(function () use ($ref, $person, $ids) {
            $now = DB::table(self::TABLE)->where('document_ref', $ref)->whereNull('sent_at')
                ->when($ids === null, fn ($q) => $q->whereNull('done_at'), fn ($q) => $q->whereIn('id', $ids))
                ->orderBy('page')->orderBy('y')->lockForUpdate()->pluck('id')->all();
            if ($now !== []) {
                DB::table(self::ANSWERS)->whereIn('note_id', $now)->update(['team_only' => true]);
                DB::table(self::TABLE)->whereIn('id', $now)->update(['sent_at' => now(), 'sent_by' => $person, 'updated_at' => now()]);
            }

            return $now;
        });
    }

    public function answer(string $id, string $text, string $person, bool $team): void
    {
        DB::table(self::ANSWERS)->insert(['id' => (string) Str::ulid(), 'note_id' => $id, 'body' => Crypt::encryptString($text),
            'written_by' => $person, 'by_team' => $team, 'team_only' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function done(string $ref, string $id, bool $done, string $person): void
    {
        DB::table(self::TABLE)->where('document_ref', $ref)->where('id', $id)
            ->update(['done_at' => $done ? now() : null, 'done_by' => $done ? $person : null, 'updated_at' => now()]);
    }

    public function remove(string $ref, string $id): void
    {
        DB::transaction(function () use ($ref, $id) {
            if (DB::table(self::TABLE)->where('document_ref', $ref)->where('id', $id)->delete() === 1) {
                DB::table(self::ANSWERS)->where('note_id', $id)->delete();
            }
        });
    }

    /** The document is gone: so is everything written on it. */
    public function forget(string $ref): void
    {
        DB::transaction(function () use ($ref) {
            DB::table(self::ANSWERS)->whereIn('note_id', DB::table(self::TABLE)->where('document_ref', $ref)->pluck('id'))->delete();
            DB::table(self::TABLE)->where('document_ref', $ref)->delete();
        });
    }
}
