<?php

namespace Shirahcan\AiClient\Laravel\DocumentSearch;

use Normalizer;

/**
 * Looks for what a person typed on one page's words. No AI and no index: a case is small enough to look through.
 *
 * Capitals, accents, punctuation and word endings do not matter ("employers address" finds "Employer's Address"). A number
 * is found however it is spaced ("U123456789" finds "U 123 456 789"). Words in quotes have to stand together.
 */
final class WordFinder
{
    private const TOGETHER = '\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}';  // written without spaces

    /** Said around what is looked for, never what is looked for, unless nothing else was typed. */
    private const SMALL = ['a', 'an', 'the', 'of', 'to', 'in', 'on', 'at', 'for', 'and', 'or', 'is', 'my', 'our', 'his', 'her', 'their',
        'le', 'la', 'les', 'de', 'du', 'des', 'et', 'un', 'une', 'au', 'aux'];

    private const ASKING = ['which', 'what', 'where', 'who', 'whose', 'does', 'do', 'did', 'has', 'have', 'was', 'were', 'are', 'can', 'find',
        'show', 'me', 'i', 'document', 'documents', 'file', 'files', 'page', 'quel', 'quelle', 'ou', 'qui', 'fichier'];

    /** Characters shown either side of what was found. */
    private const AROUND = 90;

    /** What was found stands further apart than this: the rarest of it is shown, not a whole page. */
    private const WIDE = 320;

    /** @param  list<array{kind: string, say: list<string>}>  $units  each has to be there */
    private function __construct(private readonly array $units) {}

    /** Null when nothing that can be looked for was typed. */
    public static function for(string $typed): ?self
    {
        $typed = trim(mb_substr($typed, 0, 200));
        if (preg_match('/^[\d\s.,()+\/$€£-]+$/u', $typed) === 1 && preg_match_all('/\d/', $typed) >= 4) {
            return new self([['kind' => 'number', 'say' => [implode('', array_column(self::tokens($typed), 'plain'))]]]);  // a phone number, a date, an amount
        }
        $units = [];
        $rest = preg_replace_callback('/["“”«»]([^"“”«»]+)["“”«»]/u', function ($m) use (&$units) {
            $say = array_column(self::tokens($m[1]), 'plain');
            $say === [] || $units[] = ['kind' => 'phrase', 'say' => $say];

            return ' ';
        }, $typed) ?? $typed;

        $words = [];
        foreach (preg_split('/\s+/u', $rest, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $chunk) {
            $say = array_column(self::tokens($chunk), 'plain');
            if ($say === []) {
                continue;
            }
            if (preg_match_all('/\d/', $chunk) >= 4) {
                $units[] = ['kind' => 'number', 'say' => [implode('', $say)]];
            } elseif (preg_match('/['.self::TOGETHER.']/u', $chunk) === 1) {
                $units[] = ['kind' => 'phrase', 'say' => $say];
            } else {
                array_push($words, ...$say);
            }
        }
        $asked = array_intersect(array_slice($words, 0, 1), ['which', 'what', 'where', 'who', 'whose', 'find', 'show', 'quel', 'quelle', 'qui']) !== [];
        $skip = $asked ? [...self::SMALL, ...self::ASKING] : self::SMALL;
        $matter = array_values(array_filter($words, fn ($w) => ! in_array($w, $skip, true) && (mb_strlen($w) > 1 || ctype_digit($w))));
        if ($matter === [] && $units === []) {
            $matter = $words;
        }
        foreach (array_unique($matter) as $word) {
            $units[] = ['kind' => 'word', 'say' => [self::root($word)]];
        }

        return $units === [] ? null : new self($units);
    }

    /** How many things have to be found. */
    public function size(): int
    {
        return count($this->units);
    }

    /**
     * What this page has of it; null when nothing.
     *
     * @return ?array{found: int, close: int, pieces: list<array{text: string, hit: bool}>, words: list<string>}
     *         `close`: how many words apart it stands, less is better. `words`: as they are written on the page, to mark them
     */
    public function on(string $text): ?array
    {
        $tokens = self::tokens($text);
        $spots = array_filter(array_map(fn (array $unit) => self::spots($unit, $tokens), $this->units));
        if ($spots === []) {
            return null;
        }
        [$from, $to] = self::closest($spots);
        $close = $to - $from;
        if ($tokens[$to]['end'] - $tokens[$from]['at'] > self::WIDE) {
            usort($spots, fn ($a, $b) => count($a) <=> count($b));
            [$from, $to] = $spots[0][0];
        }
        $hits = array_merge(...array_values($spots));

        return ['found' => count($spots), 'close' => $close, 'pieces' => self::pieces($text, $tokens, $hits, $from, $to),
            'words' => array_slice(array_values(array_unique(array_map(
                fn ($h) => self::tidy(substr($text, $tokens[$h[0]]['at'], $tokens[$h[1]]['end'] - $tokens[$h[0]]['at'])), $hits))), 0, 20)];
    }

    /** Where one thing stands: [first word, last word] of each place. @return list<array{int, int}> */
    private static function spots(array $unit, array $tokens): array
    {
        $out = [];
        $say = $unit['say'];
        foreach ($tokens as $i => $token) {
            if ($unit['kind'] === 'word') {
                if (self::same($token['plain'], $say[0])) {
                    $out[] = [$i, $i];
                }
            } elseif ($unit['kind'] === 'phrase') {
                $all = true;
                foreach ($say as $n => $word) {
                    $all = $all && ($tokens[$i + $n]['plain'] ?? null) === $word;
                }
                $all && $out[] = [$i, $i + count($say) - 1];
            } else {
                for ($n = $i, $run = ''; isset($tokens[$n]) && strlen($run) < strlen($say[0]); $n++) {
                    $run .= $tokens[$n]['plain'];
                    if (! str_starts_with($run, $say[0]) && ! str_starts_with($say[0], $run)) {
                        break;
                    }
                }
                // The start of a long number is enough; of a short one (a year) it is another number.
                if ($run === $say[0] || (strlen($say[0]) >= 6 && str_starts_with($run, $say[0]))) {
                    $out[] = [$i, $n - 1];
                }
            }
        }

        return $out;
    }

    private static function same(string $word, string $wanted): bool
    {
        return mb_strlen($wanted) < 3 || ctype_digit($wanted) ? $word === $wanted : str_starts_with($word, $wanted);
    }

    /** "addresses" also finds "address", and "employers" "employer". */
    private static function root(string $word): string
    {
        return mb_strlen($word) >= 5 && preg_match('/^[a-z]+$/', $word) === 1 ? (string) preg_replace('/(?:(?<=ss|sh|ch|x)es|s)$/', '', $word) : $word;
    }

    /** The shortest stretch holding one place of each. @return array{int, int} */
    private static function closest(array $spots): array
    {
        $all = [];
        foreach (array_values($spots) as $which => $places) {
            foreach ($places as $place) {
                $all[] = [...$place, $which];
            }
        }
        sort($all);
        [$best, $last] = [null, []];
        foreach ($all as [$from, $to, $which]) {
            $last[$which] = [$from, $to];
            if (count($last) === count($spots)) {
                $stretch = [min(array_column($last, 0)), max(array_column($last, 1))];
                if ($best === null || $stretch[1] - $stretch[0] < $best[1] - $best[0]) {
                    $best = $stretch;
                }
            }
        }

        return $best;
    }

    /** What stands around it, in pieces, the ones found marked. */
    private static function pieces(string $text, array $tokens, array $hits, int $from, int $to): array
    {
        [$first, $last] = [$from, $to];
        while ($first > 0 && $tokens[$from]['at'] - $tokens[$first - 1]['at'] < self::AROUND) {
            $first--;
        }
        while (isset($tokens[$last + 1]) && $tokens[$last + 1]['end'] - $tokens[$to]['end'] < self::AROUND) {
            $last++;
        }
        $marked = [];
        foreach ($hits as [$a, $b]) {
            for ($i = $a; $i <= $b; $i++) {
                $marked[$i] = true;
            }
        }
        $out = [['text' => $first > 0 ? '… ' : '', 'hit' => false]];
        $say = fn (bool $hit, int $a, int $b) => ['text' => (string) preg_replace('/\s+/u', ' ', substr($text, $a, $b - $a)), 'hit' => $hit];
        for ($i = $first; $i <= $last; $i++) {
            if ($i > $first) {
                $out[] = $say(isset($marked[$i], $marked[$i - 1]), $tokens[$i - 1]['end'], $tokens[$i]['at']);
            }
            $out[] = $say(isset($marked[$i]), $tokens[$i]['at'], $tokens[$i]['end']);
        }
        $out[] = ['text' => isset($tokens[$last + 1]) ? ' …' : (string) preg_replace('/\s+/u', ' ', rtrim(substr($text, $tokens[$last]['end']))), 'hit' => false];

        $joined = [];
        foreach ($out as $piece) {
            $end = count($joined) - 1;
            if ($end >= 0 && $joined[$end]['hit'] === $piece['hit']) {
                $joined[$end]['text'] .= $piece['text'];
            } elseif ($piece['text'] !== '') {
                $joined[] = $piece;
            }
        }

        return $joined;
    }

    /** @return list<array{plain: string, at: int, end: int}> each word, folded, and its bytes */
    private static function tokens(string $text): array
    {
        $no = self::TOGETHER;
        preg_match_all("/[{$no}]\\p{M}*|(?:(?![{$no}])[\\p{L}\\p{M}\\p{N}])+/u", $text, $m, PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($m[0] ?? [] as [$word, $at]) {
            $plain = self::plain($word);
            $plain === '' || $out[] = ['plain' => $plain, 'at' => $at, 'end' => $at + strlen($word)];
        }

        return $out;
    }

    private static function plain(string $word): string
    {
        if (preg_match('/^[A-Za-z0-9]+$/', $word) === 1) {
            return strtolower($word);
        }
        $word = mb_strtolower(Normalizer::normalize($word, Normalizer::FORM_KD) ?: $word);
        $word = preg_replace('/\p{M}+/u', '', $word) ?? $word;

        return strtr($word, ['ß' => 'ss', 'ø' => 'o', 'ł' => 'l', 'đ' => 'd', 'æ' => 'ae', 'œ' => 'oe', 'ı' => 'i']);
    }

    private static function tidy(string $words): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $words));
    }
}
