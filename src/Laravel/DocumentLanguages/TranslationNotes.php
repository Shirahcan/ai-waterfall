<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * What people said about a document's translation (1.107.0): a CORRECTION (this passage should read so) or a REPORT
 * (something is wrong here). Kept in the product's own database, so a correction outlives ai-service's 7 days.
 *
 * ⚠ The words are passages of private documents: encrypted at rest, and never put in an event or a log.
 */
class TranslationNotes
{
    public const TABLE = 'ai_document_translation_notes';

    public const CORRECTION = 'correction';

    public const REPORT = 'report';

    /** One wording per passage: correcting it again replaces the earlier one. */
    public function correct(string $ref, string $target, string $original, string $text, ?string $by): void
    {
        $this->undo($ref, $target, $original);
        $this->insert($ref, $target, self::CORRECTION, ['original' => $original, 'text' => $text], $by);
    }

    /** Back to the machine's own wording. True when there was a correction to take away. */
    public function undo(string $ref, string $target, string $original): bool
    {
        $ids = array_column(array_filter($this->corrections($ref, $target), fn ($c) => self::same($c['original'], $original)), 'id');

        return $ids !== [] && DB::table(self::TABLE)->whereIn('id', $ids)->delete() > 0;
    }

    public function report(string $ref, string $target, string $note, ?string $by): int
    {
        return $this->insert($ref, $target, self::REPORT, ['note' => $note], $by);
    }

    /** @return list<array{id: int, original: string, text: string}> oldest first */
    public function corrections(string $ref, string $target): array
    {
        return DB::table(self::TABLE)->where('document_ref', $ref)->where('target', $target)->where('kind', self::CORRECTION)
            ->orderBy('id')->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'original' => Crypt::decryptString($r->original), 'text' => Crypt::decryptString($r->text)])
            ->all();
    }

    /** A document replaced or deleted: what was said about the old file goes with it. */
    public function forget(string $ref): void
    {
        DB::table(self::TABLE)->where('document_ref', $ref)->delete();
    }

    private static function same(string $a, string $b): bool
    {
        $plain = fn (string $s) => trim(preg_replace('/\s+/u', ' ', $s) ?? $s);

        return $plain($a) === $plain($b);
    }

    /** @param  array<string, string>  $words */
    private function insert(string $ref, string $target, string $kind, array $words, ?string $by): int
    {
        return (int) DB::table(self::TABLE)->insertGetId(array_map(fn ($w) => Crypt::encryptString($w), $words) + [
            'document_ref' => $ref, 'target' => $target, 'kind' => $kind, 'made_by' => $by, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
