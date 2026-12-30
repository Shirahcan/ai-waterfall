<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

/**
 * The languages a document can be viewed in, and the order one reader sees them (1.107.0, plan
 * view-in-any-language-2026-12-22).
 *
 * Every language here was checked against ai-service's page engine: each draws with no missing letters. A product may
 * offer fewer with `ai-client.document_languages.targets`, or from a setting of its own with `offerWith()` (1.152.0).
 */
final class Languages
{
    private static ?\Closure $offered = null;

    /** ISO 639-1 => [English name, its own name]. */
    public const ALL = [
        'en' => ['English', 'English'], 'fr' => ['French', 'Français'], 'es' => ['Spanish', 'Español'],
        'pt' => ['Portuguese', 'Português'], 'ar' => ['Arabic', 'العربية'], 'zh' => ['Chinese', '中文'],
        'hi' => ['Hindi', 'हिन्दी'], 'pa' => ['Punjabi', 'ਪੰਜਾਬੀ'], 'tl' => ['Tagalog', 'Tagalog'],
        'am' => ['Amharic', 'አማርኛ'], 'bn' => ['Bengali', 'বাংলা'], 'nl' => ['Dutch', 'Nederlands'],
        'de' => ['German', 'Deutsch'], 'el' => ['Greek', 'Ελληνικά'], 'gu' => ['Gujarati', 'ગુજરાતી'],
        'ha' => ['Hausa', 'Hausa'], 'he' => ['Hebrew', 'עברית'], 'ig' => ['Igbo', 'Igbo'],
        'id' => ['Indonesian', 'Bahasa Indonesia'], 'it' => ['Italian', 'Italiano'], 'ja' => ['Japanese', '日本語'],
        'ko' => ['Korean', '한국어'], 'ku' => ['Kurdish', 'Kurdî'], 'ml' => ['Malayalam', 'മലയാളം'],
        'ne' => ['Nepali', 'नेपाली'], 'ps' => ['Pashto', 'پښتو'], 'fa' => ['Persian', 'فارسی'],
        'pl' => ['Polish', 'Polski'], 'ro' => ['Romanian', 'Română'], 'ru' => ['Russian', 'Русский'],
        'si' => ['Sinhala', 'සිංහල'], 'so' => ['Somali', 'Soomaali'], 'sw' => ['Swahili', 'Kiswahili'],
        'ta' => ['Tamil', 'தமிழ்'], 'te' => ['Telugu', 'తెలుగు'], 'th' => ['Thai', 'ไทย'],
        'tr' => ['Turkish', 'Türkçe'], 'uk' => ['Ukrainian', 'Українська'], 'ur' => ['Urdu', 'اردو'],
        'vi' => ['Vietnamese', 'Tiếng Việt'], 'yo' => ['Yoruba', 'Yorùbá'],
    ];

    /**
     * Asked each time, so a change an admin makes counts at once: `fn () => ['en', 'fr']`. Null or an empty list: the config.
     *
     * @param  (\Closure(): (list<string>|null))|null  $offered
     */
    public static function offerWith(?\Closure $offered): void
    {
        self::$offered = $offered;
    }

    /** @return list<string> */
    public static function targets(): array
    {
        $only = (self::$offered === null ? null : (self::$offered)()) ?: config('ai-client.document_languages.targets');
        $only = is_string($only) ? array_filter(array_map('trim', explode(',', $only))) : (array) $only;
        $only = array_values(array_intersect(array_map('strtolower', $only), array_keys(self::ALL)));

        return $only !== [] ? $only : array_keys(self::ALL);
    }

    public static function offers(?string $code): bool
    {
        return $code !== null && in_array($code, self::targets(), true);
    }

    /** "fr" -> "French"; a language outside the list by the system's name for it, else its code. */
    public static function name(string $code): string
    {
        if (isset(self::ALL[$code])) {
            return self::ALL[$code][0];
        }
        $name = class_exists(\Locale::class) ? (string) \Locale::getDisplayLanguage($code, 'en') : '';

        return $name !== '' ? $name : $code;
    }

    /**
     * What this reader may view the document in: their likely language first, then their other languages, then the rest
     * by name. The document's own language is never among them.
     *
     * @param  list<?string>  $likely  the reader's languages, likeliest first ("fr-CA" reads as "fr")
     * @return list<array{code: string, name: string, own_name: string, likely: bool}>
     */
    public static function choices(?string $documentLanguage, array $likely): array
    {
        $offered = array_values(array_diff(self::targets(), [$documentLanguage]));
        $theirs = [];
        foreach ([...$likely, 'en'] as $hint) {
            $code = DocumentLanguages::normalise($hint);
            if ($code !== null && in_array($code, $offered, true) && ! in_array($code, $theirs, true)) {
                $theirs[] = $code;
            }
        }
        $rest = array_values(array_diff($offered, $theirs));
        usort($rest, fn ($a, $b) => strcmp(self::name($a), self::name($b)));

        return array_map(fn ($code) => self::describe($code) + ['likely' => in_array($code, $theirs, true)], [...$theirs, ...$rest]);
    }

    /** Every language a person may say a document is in, by name. */
    public static function all(): array
    {
        $codes = array_keys(self::ALL);
        usort($codes, fn ($a, $b) => strcmp(self::name($a), self::name($b)));

        return array_map(fn ($code) => self::describe($code), $codes);
    }

    /** @return array{code: string, name: string, own_name: string} */
    public static function describe(string $code): array
    {
        return ['code' => $code, 'name' => self::name($code), 'own_name' => self::ALL[$code][1] ?? self::name($code)];
    }

    /**
     * The languages of an Accept-Language header, in the person's order ("fr-CA,fr;q=0.9,en;q=0.8" -> fr, en).
     *
     * @return list<string>
     */
    public static function fromHeader(?string $header): array
    {
        $found = [];
        foreach (explode(',', (string) $header) as $i => $part) {
            $bits = explode(';q=', str_replace(' ', '', $part));
            $code = DocumentLanguages::normalise($bits[0]);
            $weight = (float) ($bits[1] ?? 1);
            if ($code !== null && $weight > 0) {
                $found[] = [$code, $weight, $i];
            }
        }
        usort($found, fn ($a, $b) => [$b[1], $a[2]] <=> [$a[1], $b[2]]);

        return array_values(array_unique(array_column($found, 0)));
    }
}
