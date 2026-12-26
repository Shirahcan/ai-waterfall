<?php

namespace Shirahcan\AiClient\Laravel\DocumentFingerprints;

use Illuminate\Support\Facades\DB;

/**
 * Which documents are exactly the same file (1.114.0, plan shared-document-tools-2 part 10). No AI and no call to
 * ai-service: a hash of the bytes, kept in the product's own database.
 *
 * ⚠ IT NEVER LOOKS FURTHER THAN IT IS TOLD. `same()` compares the refs the product names and nothing else, so what a
 * person is told is decided by the product's own permission check: hand it only the documents that person may open.
 * "This is already under Bank statement" about a file they cannot open tells them it exists.
 *
 * ⚠ IT ONLY INFORMS. One file may rightly answer two requests; nothing here refuses, holds or removes anything.
 *
 * ⚠ Never put a hash in a payload: whoever holds one can test whether you hold that file.
 */
class DocumentFingerprints
{
    public const TABLE = 'ai_document_fingerprints';

    /** Refs per query: a long list is asked in pieces, under every database's limit on placeholders. */
    private const BATCH = 500;

    public function remember(string $ref, string $bytes): void
    {
        if ($bytes !== '') {
            $this->write($ref, hash('sha256', $bytes));
        }
    }

    /** The same from a file on this server, without holding it in memory. False when it cannot be read. */
    public function rememberFile(string $ref, string $path): bool
    {
        $hash = is_file($path) && filesize($path) > 0 ? @hash_file('sha256', $path) : false;
        if (! is_string($hash)) {
            return false;
        }
        $this->write($ref, $hash);

        return true;
    }

    /** A copy holds the original's own bytes: no need to read it again. Nothing when the original has none yet. */
    public function copy(string $from, string $to): void
    {
        $hash = DB::table(self::TABLE)->where('document_ref', $from)->value('content_hash');
        if ($hash !== null) {
            $this->write($to, (string) $hash);
        }
    }

    /** It could not be read. Counted, so the backfill stops trying a file that never reads. */
    public function failed(string $ref): void
    {
        $now = now();
        DB::table(self::TABLE)->insertOrIgnore(['document_ref' => $ref, 'attempts' => 0, 'created_at' => $now, 'updated_at' => $now]);
        DB::table(self::TABLE)->where('document_ref', $ref)->increment('attempts', 1, ['updated_at' => $now]);
    }

    /** A document replaced under the same ref, or deleted. */
    public function forget(string $ref): void
    {
        DB::table(self::TABLE)->where('document_ref', $ref)->delete();
    }

    /**
     * For each of $refs, the refs in $among holding exactly the same file, in the order $among gives them.
     *
     * @param  list<string>  $refs  the documents being shown
     * @param  list<string>  $among  every document this reader may open and that belongs with them
     * @return array<string, list<string>> only refs that have a twin; a document is never its own
     */
    public function same(array $refs, array $among): array
    {
        $among = array_values(array_unique($among));
        $hashes = $this->hashes([...$refs, ...$among]);

        $byHash = [];
        foreach ($among as $ref) {
            if (isset($hashes[$ref])) {
                $byHash[$hashes[$ref]][] = $ref;
            }
        }

        $out = [];
        foreach (array_unique($refs) as $ref) {
            $others = isset($hashes[$ref]) ? array_values(array_diff($byHash[$hashes[$ref]] ?? [], [$ref])) : [];
            if ($others !== []) {
                $out[$ref] = $others;
            }
        }

        return $out;
    }

    /**
     * Of these refs, the ones with no fingerprint yet that have not failed $maxAttempts times.
     *
     * @param  list<string>  $refs
     * @return list<string>
     */
    public function unread(array $refs, int $maxAttempts = 3): array
    {
        $refs = array_values(array_unique($refs));
        $done = [];
        foreach (array_chunk($refs, self::BATCH) as $some) {
            $done = [...$done, ...DB::table(self::TABLE)->whereIn('document_ref', $some)
                ->where(fn ($q) => $q->whereNotNull('content_hash')->orWhere('attempts', '>=', $maxAttempts))
                ->pluck('document_ref')->all()];
        }

        return array_values(array_diff($refs, $done));
    }

    /**
     * @param  list<string>  $refs
     * @return array<string, string>
     */
    private function hashes(array $refs): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($refs)), self::BATCH) as $some) {
            $out += DB::table(self::TABLE)->whereIn('document_ref', $some)->whereNotNull('content_hash')
                ->pluck('content_hash', 'document_ref')->all();
        }

        return $out;
    }

    private function write(string $ref, string $hash): void
    {
        $now = now();
        DB::table(self::TABLE)->upsert(
            [['document_ref' => $ref, 'content_hash' => $hash, 'attempts' => 0, 'created_at' => $now, 'updated_at' => $now]],
            ['document_ref'],
            ['content_hash', 'attempts', 'updated_at'],
        );
    }
}
