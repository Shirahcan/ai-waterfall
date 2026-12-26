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

    /** @var list<string> asked about during this request ({@see CheckUploads}); one store a request, bound as scoped */
    private array $asked = [];

    public function startListening(): void
    {
        $this->asked = [];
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

    public function checking(string $ref, ?string $checkId = null): void
    {
        $this->write($ref, ['status' => self::CHECKING, 'check_id' => $checkId, 'error' => null]);
    }

    /** @param  array{verdict?: string, problems?: list<string>, pages?: list<array{page: int, problems: list<string>}>}  $said */
    public function remember(string $ref, array $said): void
    {
        $verdict = $said['verdict'] ?? '';
        $this->write($ref, ['status' => self::READY, 'verdict' => in_array($verdict, ['good', 'look', 'poor'], true) ? $verdict : 'good',
            'problems' => json_encode(array_values((array) ($said['problems'] ?? []))),
            'pages' => json_encode(array_values(array_filter((array) ($said['pages'] ?? []), fn ($p) => ($p['problems'] ?? []) !== []))),
            'check_id' => null, 'error' => null, 'checked_at' => now()]);
    }

    public function failed(string $ref, string $why): void
    {
        $this->write($ref, ['status' => self::FAILED, 'check_id' => null, 'error' => mb_substr($why, 0, 255)]);
    }

    /** A document replaced under its ref, or deleted: the old answer must not describe the new file. */
    public function forget(string $ref): void
    {
        DB::table(self::TABLE)->where('document_ref', $ref)->delete();
    }

    /** @param  array<string, mixed>  $values */
    private function write(string $ref, array $values): void
    {
        DB::table(self::TABLE)->upsert([$values + ['document_ref' => $ref, 'created_at' => now(), 'updated_at' => now()]],
            ['document_ref'], [...array_keys($values), 'updated_at']);
    }
}
