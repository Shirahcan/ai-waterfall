<?php

namespace Shirahcan\AiClient\Redaction;

/**
 * One detected string -> what goes in its place. Pure: no I/O.
 *
 * Name rules, deterministically:
 *  - "John Doe" -> "John D"; "JOHN DOE" -> "JOHN D" (the case is the document's own); includeDot -> "John D.".
 *  - "John Michael Doe" -> "John D"; keepMiddleName -> "John Michael D".
 *  - "Mary Jane Watson" -> "Mary W" (owner 2026-12-20; the spec said "Mary Jane W"): only the FIRST given name is
 *    kept, a second given name or a middle name alike, unless keepMiddleName.
 *  - "Sarah Smith-Jones" -> "Sarah S"; preserveHyphenInitials -> "Sarah S-J".
 *  - "Doe, John" (surname first) -> "D, John". Honorifics kept ("Dr. John Doe" -> "Dr. John D"); suffixes
 *    ("Jr.", "III", "PhD") dropped, since they narrow down who the person is.
 *  - A lone word is treated as a surname ("Mr. Doe" later in a letter) and initialled; {@see surnameMappings()}
 *    gives the detector the exact surname -> initial pairs of a full name already seen.
 */
final class RedactionTransformer
{
    private const HONORIFICS = ['mr', 'mrs', 'ms', 'miss', 'mx', 'dr', 'prof', 'sir', 'madam', 'rev', 'engr', 'chief', 'alhaji', 'alhaja', 'pastor'];

    private const SUFFIXES = ['jr', 'sr', 'ii', 'iii', 'iv', 'phd', 'md', 'esq', 'mba', 'cpa', 'pmp', 'pe', 'peng'];

    /** @param  string  $salt  per document, so hash tokens cannot be joined across documents */
    public function __construct(private readonly string $salt) {}

    /** @param  array<string, mixed>  $rule  from {@see RedactionPolicy::ruleFor()} */
    public function transform(string $type, string $text, array $rule): string
    {
        return match ($rule['action']) {
            'keep' => $text,
            'omit' => '',
            'replace' => (string) $rule['value'],
            'initial_last_name' => $this->initialLastName($text, $rule),
            'initials_only' => $this->initialsOnly($text, (bool) ($rule['includeDot'] ?? true)),
            'mask' => $this->mask($type, $text, (int) ($rule['visibleStart'] ?? 1), (int) ($rule['visibleEnd'] ?? 0)),
            'hash_token' => $this->hashToken($type, $text, (string) ($rule['prefix'] ?? ($this->isName($type) ? 'CAND' : 'ID'))),
        };
    }

    /**
     * For a full name already transformed, the surname -> replacement pairs a later lone mention should use
     * ("Doe" -> "D", "DOE" -> "D"), so "References for Mr. Doe" follows the header's "John D".
     *
     * @return array<string, string>
     */
    public function surnameMappings(string $fullName, array $rule): array
    {
        $parts = $this->parts($fullName);
        if (count($parts['names']) < 2) {
            return [];
        }
        $surname = end($parts['names']);

        return [$surname => $this->initialOf($surname, $rule)];
    }

    private function initialLastName(string $text, array $rule): string
    {
        $parts = $this->parts($text);
        $names = $parts['names'];
        if ($names === []) {
            return $text;
        }
        if ($parts['commaFirst']) {
            // "Doe, John Michael": the surname is the part before the comma.
            $surname = array_shift($names);

            return trim(implode(' ', [...$parts['honorifics'], $this->initialOf($surname, $rule).',',
                ...$this->given($names, $rule)]));
        }
        $surname = array_pop($names);
        $kept = $this->given($names, $rule);

        return trim(implode(' ', [...$parts['honorifics'], ...$kept, $this->initialOf($surname, $rule)]));
    }

    /** @return list<string> the given names kept: the first one only, or all of them with keepMiddleName */
    private function given(array $names, array $rule): array
    {
        if ($names === [] || ! empty($rule['keepMiddleName'])) {
            return $names;
        }

        return [$names[0]];
    }

    private function initialOf(string $surname, array $rule): string
    {
        $dot = ! empty($rule['includeDot']) ? '.' : '';
        if (! empty($rule['preserveHyphenInitials']) && str_contains($surname, '-')) {
            $pieces = array_filter(explode('-', $surname), fn ($p) => $p !== '');

            return implode('-', array_map(fn ($p) => mb_substr($p, 0, 1).$dot, $pieces));
        }

        return mb_substr($surname, 0, 1).$dot;
    }

    private function initialsOnly(string $text, bool $dot): string
    {
        $names = $this->parts($text)['names'];

        return implode('', array_map(fn ($n) => mb_strtoupper(mb_substr($n, 0, 1)).($dot ? '.' : ''), $names));
    }

    /** Letters and digits obscured, punctuation kept, so "j***@g***.com" still reads as an email. */
    private function mask(string $type, string $text, int $start, int $end): string
    {
        if ($type === 'email' && preg_match('/^([^@]+)@(.+?)(\.[^.]+)$/u', $text, $m) === 1) {
            // Every character of the local part and the domain name is hidden, dots included: only the TLD shows.
            return $this->maskRun($m[1], $start, $end, true).'@'.$this->maskRun($m[2], $start, $end, true).$m[3];
        }

        return $this->maskRun($text, $start, $end);
    }

    private function maskRun(string $run, int $start, int $end, bool $everyChar = false): string
    {
        $chars = mb_str_split($run);
        $positions = array_keys(array_filter($chars, fn ($c) => $everyChar || preg_match('/[\p{L}\p{N}]/u', $c) === 1));
        $count = count($positions);
        foreach ($positions as $i => $pos) {
            if ($i >= $start && $i < $count - $end) {
                $chars[$pos] = '*';
            }
        }
        // Runs of stars collapse to three, so the mask never tells the length.
        return preg_replace('/\*+/', '***', implode('', $chars));
    }

    private function hashToken(string $type, string $text, string $prefix): string
    {
        $normal = mb_strtolower(preg_replace('/\s+/u', ' ', trim($text)));
        $kind = $this->isName($type) ? 'name' : $type;

        return $prefix.'-'.strtoupper(substr(hash_hmac('sha256', $kind.'|'.$normal, $this->salt), 0, 4));
    }

    private function isName(string $type): bool
    {
        return in_array($type, ['full_name', 'first_name', 'last_name', 'person'], true);
    }

    /** @return array{honorifics: list<string>, names: list<string>, commaFirst: bool} */
    private function parts(string $text): array
    {
        $commaFirst = preg_match('/^\s*[^,\s]+(?:[\s-][^,\s]+)?\s*,\s*\S/u', $text) === 1
            && ! preg_match('/,\s*(jr|sr|ii|iii|iv|phd|md|esq)\.?\s*$/iu', $text);
        $tokens = preg_split('/[\s,]+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $honorifics = [];
        while ($tokens !== [] && in_array($this->bare($tokens[0]), self::HONORIFICS, true)) {
            $honorifics[] = array_shift($tokens);
        }
        while ($tokens !== [] && in_array($this->bare(end($tokens)), self::SUFFIXES, true)) {
            array_pop($tokens);
        }

        return ['honorifics' => $honorifics, 'names' => array_values($tokens), 'commaFirst' => $commaFirst && count($tokens) > 1];
    }

    private function bare(string $token): string
    {
        return mb_strtolower(trim($token, '.'));
    }
}
