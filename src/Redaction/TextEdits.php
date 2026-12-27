<?php

namespace Shirahcan\AiClient\Redaction;

/**
 * Edits written into plain text so nothing looks torn out (1.145.0): an emptied field goes with one divider, a label or
 * a joining word left hanging goes too, and no space or stop is doubled.
 *
 * ⚠ THE SAME RULES AS THE FILES: a port of ai-service's `ops/anonymizer/cleanup.py` (`apply`). That one is Python because
 * the page patchers are; tests/fixtures/redaction_cleanup.json holds ITS answers and TextAnonymizerTest checks this class
 * against them. Change one, change the other, and make the file again.
 */
final class TextEdits
{
    private const SEPARATORS = '|•·–—\/,;';

    private const LABEL = '/(?:(?:^|(?<=[\s|•·,;(]))(?:e-?mail|email address|phone|tel(?:ephone)?|mobile|cell|whatsapp|fax|linkedin|github|'
        .'website|web|portfolio|twitter|x|address|home address|dob|date of birth)\s*[:\-–]?\s*$|[✉☎📞📧📱🏠🔗☏]\x{FE0F}?\s*$)/iu';

    /** Lower case only: "Toronto, ON" before a removed postal code is a province, not the word "on". */
    private const CONNECTOR = '/[ \t]+(?:at|via|on|through|by|to|or|and|is)[ \t]*$/u';

    /** A sentence that only introduced the removed value: "Paid by deposit. Questions: <email>." */
    private const LEAD_IN = '/(?<=[.!?])[ \t]+[^.!?:]{1,40}:[ \t]*$/u';

    private const CLOSES = '.,;:!?)]';

    /** @var list<string> */
    private array $c;

    /** @var array<int, true> */
    private array $gone = [];

    /** @var array<int, true> characters a replacement is written over: content, never tidied away */
    private array $held = [];

    /** @var array<int, string> the last character each replacement writes, so "W." + "." is never "W.." */
    private array $ends = [];

    private function __construct(private readonly string $text)
    {
        $this->c = mb_str_split($text);
    }

    /** @param  list<array{start: int, end: int, replacement: string}>  $edits  offsets in characters */
    public static function apply(string $text, array $edits): string
    {
        return $edits === [] ? $text : (new self($text))->run($edits);
    }

    private function run(array $edits): string
    {
        usort($edits, fn ($a, $b) => $a['start'] <=> $b['start']);
        $n = count($this->c);
        $write = [];
        $omits = [];
        foreach ($edits as $e) {
            [$start, $end, $say] = [(int) $e['start'], (int) $e['end'], (string) $e['replacement']];
            if ($start < 0 || $start >= $end || $end > $n) {
                continue;
            }
            if ($say === '') {
                $omits[] = [$start, $end];
            } elseif (array_filter($write, fn ($w) => $start < $w[1] && $w[0] < $end) === []) {
                $write[$start] = [$start, $end, $say];
            }
        }
        foreach ($write as [$a, $b, $say]) {
            for ($i = $a; $i < $b; $i++) {
                $this->held[$i] = true;
            }
            $this->ends[$b - 1] = mb_substr($say, -1);
        }
        foreach ($omits as [$a, $b]) {
            $before = mb_substr($this->text, 0, $a);
            if (preg_match(self::LABEL, $before, $m) === 1 && ! self::blank($m[0])) {
                $a -= mb_strlen($m[0]);
            }
            for ($i = $a; $i < $b; $i++) {
                $this->drop($i);
            }
        }
        $from = 0;
        for ($i = 0; $i <= $n; $i++) {
            if ($i < $n && $this->c[$i] !== "\n") {
                continue;
            }
            for ($p = $from; $p < $i; $p++) {
                if (isset($this->gone[$p])) {
                    $this->tidyLine($from, $i);
                    break;
                }
            }
            $from = $i + 1;
        }

        $out = '';
        for ($i = 0; $i < $n; $i++) {
            if (isset($write[$i])) {
                $out .= $write[$i][2];
            }
            if (! isset($this->held[$i]) && ! isset($this->gone[$i])) {
                $out .= $this->c[$i];
            }
        }

        // Nothing but punctuation left: the paragraph went with its value.
        return preg_replace('/[\s'.self::SEPARATORS.'.:()\-\[\]]+/u', '', $out) === '' ? '' : (string) preg_replace('/^\s+|\s+$/u', '', $out);
    }

    private static function blank(string $s): bool
    {
        return preg_match('/^\s*$/u', $s) === 1;
    }

    private function drop(int $i): void
    {
        if (! isset($this->held[$i])) {
            $this->gone[$i] = true;
        }
    }

    private function isSeparator(int $i): bool
    {
        return preg_match('/^['.self::SEPARATORS.']$/u', $this->c[$i]) === 1;
    }

    /** @return list<int> what is left of a stretch */
    private function kept(int $from, int $to): array
    {
        return $from < $to ? array_values(array_filter(range($from, $to - 1), fn ($i) => ! isset($this->gone[$i]))) : [];
    }

    /** @param  list<int>  $at */
    private function string(array $at): string
    {
        return implode('', array_map(fn ($i) => $this->c[$i], $at));
    }

    private function tidyLine(int $lo, int $hi): void
    {
        $this->emptiedFields($lo, $hi);
        $this->hangingWords($lo, $hi);

        // Spaces: none at the line's edges, none doubled or before punctuation where something was removed.
        $kept = $this->kept($lo, $hi);
        while ($kept !== [] && self::blank($this->c[$kept[0]]) && ! isset($this->held[$kept[0]])) {
            $this->gone[array_shift($kept)] = true;
        }
        while ($kept !== [] && self::blank($this->c[end($kept)]) && ! isset($this->held[end($kept)])) {
            $this->gone[array_pop($kept)] = true;
        }
        for ($k = 0; $k + 1 < count($kept); $k++) {
            [$x, $y] = [$kept[$k], $kept[$k + 1]];
            if ($y - $x > 1 && in_array($this->c[$x], [' ', "\t"], true) && ! isset($this->held[$x])
                && (in_array($this->c[$y], [' ', "\t"], true) || str_contains(self::CLOSES, $this->c[$y]))) {
                $this->gone[$x] = true;
            }
        }
        // A stop doubled across a removal: "Contact Mary W. at <email>." -> "Contact Mary W."
        $kept = $this->kept($lo, $hi);
        for ($k = 0; $k + 1 < count($kept); $k++) {
            [$x, $y] = [$kept[$k], $kept[$k + 1]];
            $last = isset($this->held[$x]) ? ($this->ends[$x] ?? $this->c[$x]) : $this->c[$x];
            if ($y - $x > 1 && $last === '.' && $this->c[$y] === '.' && ! isset($this->held[$y])) {
                $this->gone[$y] = true;
            }
        }
    }

    /** A field (text between dividers) the omissions emptied goes with exactly one divider: its left one, else its right. */
    private function emptiedFields(int $lo, int $hi): void
    {
        $bounds = [$lo - 1];
        for ($i = $lo; $i < $hi; $i++) {
            if (! isset($this->gone[$i]) && ! isset($this->held[$i]) && $this->isSeparator($i)) {
                $bounds[] = $i;
            }
        }
        $bounds[] = $hi;
        $last = count($bounds) - 1;
        for ($k = 0; $k < $last; $k++) {
            $emptied = false;
            $holds = false;
            for ($i = $bounds[$k] + 1; $i < $bounds[$k + 1]; $i++) {
                $emptied = $emptied || isset($this->gone[$i]);
                $holds = $holds || (! isset($this->gone[$i]) && (isset($this->held[$i]) || ! self::blank($this->c[$i])));
            }
            if (! $emptied || $holds) {
                continue;
            }
            for ($i = $bounds[$k] + 1; $i < $bounds[$k + 1]; $i++) {
                $this->drop($i);
            }
            if ($k > 0 && ! isset($this->gone[$bounds[$k]])) {
                $this->drop($bounds[$k]);
            } elseif ($k + 1 < $last && ! isset($this->gone[$bounds[$k + 1]])) {
                $this->drop($bounds[$k + 1]);
            }
        }
    }

    /** "Contact Mary W. at <email>." -> "Contact Mary W." */
    private function hangingWords(int $lo, int $hi): void
    {
        for ($pass = 0; $pass < 4; $pass++) {
            $changed = false;
            for ($i = $lo; $i < $hi; $i = $j ?? $i + 1) {
                $j = null;
                if (! isset($this->gone[$i])) {
                    continue;
                }
                $j = $i;
                while ($j < $hi && isset($this->gone[$j])) {
                    $j++;
                }
                $kept = $this->kept($lo, $i);
                $before = $this->string($kept);
                $after = (string) preg_replace('/^\s+/u', '', $this->string($this->kept($j, $hi)));
                $next = mb_substr($after, 0, 1);
                $found = preg_match(self::CONNECTOR, $before, $m) === 1
                    || (($after === '' || $next === '.') && preg_match(self::LEAD_IN, $before, $m) === 1);
                if (! $found || ($after !== '' && ! str_contains(self::CLOSES, $next))) {
                    continue;
                }
                foreach (array_slice($kept, -mb_strlen($m[0])) as $p) {
                    if (! isset($this->held[$p])) {
                        $this->gone[$p] = true;
                        $changed = true;
                    }
                }
            }
            if (! $changed) {
                return;
            }
        }
    }
}
