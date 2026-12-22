<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

use Illuminate\Support\Facades\DB;

/**
 * The language each reader last chose to view a document in (1.107.0): the best guess at the one they will want next.
 * On the account, so it follows them to another device. `$reader` is the product's own id for the person.
 */
class ReaderLanguages
{
    public const TABLE = 'ai_reader_languages';

    public function last(string $reader): ?string
    {
        $language = DB::table(self::TABLE)->where('reader_ref', $reader)->value('language');

        return $language !== null ? (string) $language : null;
    }

    public function chose(string $reader, string $language): void
    {
        $code = DocumentLanguages::normalise($language);
        if ($code === null) {
            return;
        }
        DB::table(self::TABLE)->upsert([['reader_ref' => $reader, 'language' => $code, 'created_at' => now(), 'updated_at' => now()]],
            ['reader_ref'], ['language', 'updated_at']);
    }
}
