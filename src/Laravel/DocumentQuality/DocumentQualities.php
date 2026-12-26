<?php

namespace Shirahcan\AiClient\Laravel\DocumentQuality;

use Illuminate\Support\Facades\DB;

/**
 * Whether each uploaded document can be read: the shared store (1.116.0). Written by {@see CheckDocumentQualityJob}, drawn
 * by ai-ui's `DocumentQualityNote`.
 *
 * ⚠ IT ADVISES. Never refuse a document on it: the only copy of a paper may be a bad one. No row means "not checked",
 * never "fine".
 */
final class DocumentQualities
{
    public const TABLE = 'ai_document_qualities';

    public const CHECKING = 'checking';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /** A file where the product stores it, by the id it is stored under (1.138.0): {@see stored()}. */
    public const STORED = 'stored:';

    /** @var list<string> asked about during this request ({@see CheckUploads}); one store a request, bound as scoped */
    private array $asked = [];

    /** @var array<string, true> the files this request brought, by hash: they are about to be checked */
    private array $arriving = [];

    /** @var list<string> */
    private array $storedSinceListening = [];

    public function startListening(): void
    {
        $this->asked = $this->arriving = $this->storedSinceListening = [];
    }

    public function arriving(string $bytes): void
    {
        $this->arriving[hash('sha256', $bytes)] = true;
    }

    /** The upload was refused after all: nothing is said of what it stored. */
    public function forgetStoredSinceListening(): void
    {
        array_map($this->forget(...), $this->storedSinceListening);
        $this->storedSinceListening = [];
    }

    /**
     * The product has just stored this file under this id (1.138.0). Call it from the ONE place your files are stored
     * through, for every file: the answer then belongs to the document, for everybody who can open it, on any device.
     *
     * It is found by the file itself, so it also holds for a copy, and for a file kept only later (an application sent
     * after its papers were chosen). A file nobody checked gets nothing. Never fatal, and it asks nothing of a model.
     */
    public function stored(string $id, string $bytes): void
    {
        try {
            $hash = hash('sha256', $bytes);
            if (isset($this->arriving[$hash])) {
                $this->checking(self::STORED.$id, null, $hash);
                $this->storedSinceListening[] = self::STORED.$id;

                return;
            }
            $known = DB::table(self::TABLE)->where('content_hash', $hash)->where(fn ($q) => $q->where('status', self::READY)
                ->orWhere(fn ($r) => $r->where('status', self::CHECKING)->where('updated_at', '>=', now()->subMinutes(10))))
                ->orderByDesc('checked_at')->first();
            if ($known !== null) {
                $this->write(self::STORED.$id, ['content_hash' => $hash] + self::answerOf($known));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** The stored document was deleted. Never fatal. */
    public function removed(string $id): void
    {
        try {
            $this->forget(self::STORED.$id);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * What to say beside these stored documents, by the id each is stored under: found, never "checking", because whoever
     * reads it need not be the person who has just sent it.
     *
     * @param  iterable<string|null>  $ids
     * @return array<string, array<string, mixed>>
     */
    public function notesOnStored(iterable $ids): array
    {
        $refs = [];
        foreach ($ids as $id) {
            if ((string) $id !== '') {
                $refs[self::STORED.$id] = (string) $id;
            }
        }
        $out = [];
        foreach ($this->notes(array_keys($refs)) as $ref => $note) {
            if ($note['status'] === self::READY) {
                $out[$refs[$ref]] = $note;
            }
        }

        return $out;
    }

    /** @return list<string> */
    public function askedSinceListening(): array
    {
        return array_values(array_unique($this->asked));
    }

    /**
     * A person has just sent this document (1.120.0). It reads "checking" from now, not from when a worker gets to it, or a
     * screen that looks again only while something is being checked would never look. Queued after the commit: the
     * product's row is what says where the file is. Never fatal to the upload.
     */
    public function ask(string $ref): void
    {
        try {
            $this->checking($ref);
            CheckDocumentQualityJob::dispatch($ref)->afterCommit();
            $this->asked[] = $ref;
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * What to say about these documents, and only about the ones there is something to say of: being checked now, or not
     * easy to read. One query for a whole list.
     *
     * @param  list<string>  $refs
     * @return array<string, array{status: string, verdict: ?string, problems: list<string>, pages: list<array{page: int, problems: list<string>}>}> by ref
     */
    public function notes(array $refs): array
    {
        if ($refs === []) {
            return [];
        }
        $rows = DB::table(self::TABLE)->whereIn('document_ref', $refs)->where(fn ($q) => $q
            ->where(fn ($r) => $r->where('status', self::READY)->whereIn('verdict', ['look', 'poor']))
            // A job that died must not leave "checking" on the screen for ever.
            ->orWhere(fn ($r) => $r->where('status', self::CHECKING)->where('updated_at', '>=', now()->subMinutes(10))))->get();
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->document_ref] = ['status' => (string) $row->status, 'verdict' => $row->verdict,
                'problems' => (array) json_decode((string) $row->problems, true), 'pages' => (array) json_decode((string) $row->pages, true)];
        }

        return $out;
    }

    /** @return array{status: string, check_id: ?string}|null */
    public function state(string $ref): ?array
    {
        $row = DB::table(self::TABLE)->where('document_ref', $ref)->first(['status', 'check_id']);

        return $row === null ? null : ['status' => (string) $row->status, 'check_id' => $row->check_id];
    }

    /** @param  ?string  $hash  SHA-256 of the file, once known: its answer goes to every stored copy of it */
    public function checking(string $ref, ?string $checkId = null, ?string $hash = null): void
    {
        $this->write($ref, ['status' => self::CHECKING, 'check_id' => $checkId, 'error' => null] + ($hash === null ? [] : ['content_hash' => $hash]));
    }

    /** @param  array{verdict?: string, problems?: list<string>, pages?: list<array{page: int, problems: list<string>}>}  $said */
    public function remember(string $ref, array $said): void
    {
        $verdict = $said['verdict'] ?? '';
        $this->write($ref, ['status' => self::READY, 'verdict' => in_array($verdict, ['good', 'look', 'poor'], true) ? $verdict : 'good',
            'problems' => json_encode(array_values((array) ($said['problems'] ?? []))),
            'pages' => json_encode(array_values(array_filter((array) ($said['pages'] ?? []), fn ($p) => ($p['problems'] ?? []) !== []))),
            'check_id' => null, 'error' => null, 'checked_at' => now()]);
        $this->tellStored($ref);
    }

    public function failed(string $ref, string $why): void
    {
        $this->write($ref, ['status' => self::FAILED, 'check_id' => null, 'error' => mb_substr($why, 0, 255)]);
        $this->tellStored($ref);
    }

    /** A document replaced under its ref, or deleted: the old answer must not describe the new file. */
    public function forget(string $ref): void
    {
        DB::table(self::TABLE)->where('document_ref', $ref)->delete();
    }

    /** The stored documents that wait for this file's answer get it. */
    private function tellStored(string $ref): void
    {
        $row = DB::table(self::TABLE)->where('document_ref', $ref)->first();
        if (($row->content_hash ?? null) !== null) {
            DB::table(self::TABLE)->where('content_hash', $row->content_hash)->where('status', self::CHECKING)
                ->where('document_ref', 'like', self::STORED.'%')->update(self::answerOf($row) + ['updated_at' => now()]);
        }
    }

    /** @return array<string, mixed> */
    private static function answerOf(object $row): array
    {
        return ['status' => $row->status, 'verdict' => $row->verdict, 'problems' => $row->problems, 'pages' => $row->pages,
            'check_id' => null, 'error' => $row->error, 'checked_at' => $row->checked_at];
    }

    /** @param  array<string, mixed>  $values */
    private function write(string $ref, array $values): void
    {
        DB::table(self::TABLE)->upsert([$values + ['document_ref' => $ref, 'created_at' => now(), 'updated_at' => now()]],
            ['document_ref'], [...array_keys($values), 'updated_at']);
    }
}
