<?php

namespace Shirahcan\AiClient\Laravel\PageTools;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;

/**
 * Whose each piece of page work is (1.116.0). ai-service knows the product, never the person, so an id alone would open
 * anybody's passport scan. Kept as long as ai-service keeps the file.
 */
final class PageToolRuns
{
    public const KEEP_DAYS = 7;

    public static function keep(string $id, Authenticatable $person): void
    {
        Cache::put(self::key($id), self::who($person), now()->addDays(self::KEEP_DAYS));
    }

    public static function isFor(string $id, ?Authenticatable $person): bool
    {
        return $person !== null && $id !== '' && Cache::get(self::key($id)) === self::who($person);
    }

    /** The class too: a client 7 and an admin 7 are two people where a product keeps them in two tables. */
    private static function who(Authenticatable $person): string
    {
        return $person::class.':'.$person->getAuthIdentifier();
    }

    private static function key(string $id): string
    {
        return 'ai-client:page-tools:'.sha1($id);
    }
}
