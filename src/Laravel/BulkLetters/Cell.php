<?php

namespace Shirahcan\AiClient\Laravel\BulkLetters;

use DateTimeImmutable;

/**
 * What a spreadsheet's cell says, as a blank takes it (1.132.0). ⚠ Never a guess: words that cannot be read as what the
 * blank asks for are given back as they are, and `AnswerSheet::fault()` then says so to the person.
 */
final class Cell
{
    /** 3/4/2026, 03-04-2026, 3.4.2026: two of its numbers could each be the month. */
    private const NUMBERS = '/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4})$/';

    private const WRITTEN = ['!F j, Y', '!F j Y', '!M j, Y', '!M j Y', '!j F Y', '!j M Y', '!j-M-Y', '!Y/m/d'];

    /** @param  ?string  $order  dmy or mdy, for a date written in numbers */
    public static function as(array $blank, string $words, ?string $order = null): mixed
    {
        $words = trim($words);
        if ($words === '') {
            return null;
        }

        return match ($blank['type']) {
            'date' => self::date($words, $order) ?? $words,
            'number' => self::number($words),
            'checkbox' => match (mb_strtolower($words)) {
                'yes', 'y', 'true', '1', 'x', 'oui' => true,
                'no', 'n', 'false', '0', 'non' => false,
                default => $words,
            },
            'choice' => collect($blank['options'] ?? [])->first(fn ($o) => mb_strtolower(trim((string) $o)) === mb_strtolower($words), $words),
            // On a plain line a date is written out, as a person would.
            default => preg_match('/^\d{4}-\d\d-\d\d$/', $words) === 1 && ($day = self::exact('!Y-m-d', $words)) !== null ? $day->format('F j, Y') : $words,
        };
    }

    /**
     * Which number comes first in a column's dates: `dmy`, `mdy`, or `ask` when nothing in it tells. Null when no date in
     * it is written in numbers.
     *
     * @param  list<string>  $cells
     */
    public static function order(array $cells): ?string
    {
        $day = $month = $seen = false;
        foreach ($cells as $cell) {
            if (preg_match(self::NUMBERS, trim($cell), $n) === 1) {
                $seen = true;
                $day = $day || (int) $n[1] > 12;
                $month = $month || (int) $n[2] > 12;
            }
        }

        return ! $seen ? null : ($day === $month ? 'ask' : ($day ? 'dmy' : 'mdy'));
    }

    private static function date(string $words, ?string $order): ?string
    {
        if (preg_match('/^\d{4}-\d\d-\d\d$/', $words) === 1) {
            return $words;
        }
        if (preg_match(self::NUMBERS, $words, $n) === 1) {
            [$d, $m] = $order === 'dmy' ? [(int) $n[1], (int) $n[2]] : [(int) $n[2], (int) $n[1]];

            return in_array($order, ['dmy', 'mdy'], true) && checkdate($m, $d, (int) $n[3]) ? sprintf('%04d-%02d-%02d', $n[3], $m, $d) : null;
        }
        foreach (self::WRITTEN as $format) {
            if (($day = self::exact($format, $words)) !== null) {
                return $day->format('Y-m-d');
            }
        }

        return null;
    }

    private static function exact(string $format, string $words): ?DateTimeImmutable
    {
        $day = DateTimeImmutable::createFromFormat($format, $words);
        $errors = DateTimeImmutable::getLastErrors();

        // "February 30" is turned into March 2 with a warning: that is not what the cell says.
        return $day === false || ($errors !== false && $errors['warning_count'] + $errors['error_count'] > 0) ? null : $day;
    }

    private static function number(string $words): string
    {
        $bare = (string) preg_replace('/^(?:CA|US|C|A)?[$€£]|[$€£]$|\s|\x{00A0}|\x{202F}/u', '', $words);
        if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $bare) === 1) {
            return str_replace(',', '', $bare);
        }

        return preg_match('/^-?\d+,\d{1,2}$/', $bare) === 1 ? str_replace(',', '.', $bare) : (is_numeric($bare) ? $bare : $words);
    }
}
