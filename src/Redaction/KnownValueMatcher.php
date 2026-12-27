<?php

namespace Shirahcan\AiClient\Redaction;

/**
 * The most certain detection there is: the caller already knows
 * the person's details (MployNow's parse has the candidate's name, email and phone), so every written form of each
 * is found by exact match before any model runs. Confidence 1.0, tier `known`.
 *
 * Names follow MployNow's rule (`AiResumeAnonymizerService::namePatterns`): multi-word forms of the name, and a
 * surname only behind an honorific ("Ms. Lovelace"). A lone first or last name is NOT matched on its own: it
 * collides with employers, schools and products ("Grace Hospital", "Baker Street").
 */
final class KnownValueMatcher
{
    public const TIER = 'known';

    /** Hint keys a caller may send -> the entity type they are. */
    private const HINTS = [
        'full_name' => 'full_name', 'email' => 'email', 'phone' => 'phone_number', 'phone_number' => 'phone_number',
        'street_address' => 'street_address', 'address' => 'street_address', 'postal_code' => 'postal_code',
        'linkedin_url' => 'social_url', 'github_url' => 'social_url', 'social_url' => 'social_url',
        'website_url' => 'website_url', 'portfolio_url' => 'website_url', 'date_of_birth' => 'date_of_birth',
    ];

    private const HONORIFICS = 'Mr|Mrs|Ms|Miss|Mx|Dr|Prof|Engr|Chief|Pastor';

    /**
     * @param  list<array{id: string, text: string}>  $blocks
     * @param  array<string, mixed>  $hints  e.g. `{full_name, email, phone}`; other keys are ignored
     * @return list<array<string, mixed>>
     */
    public function find(array $blocks, array $hints): array
    {
        $spans = [];
        foreach ($hints as $key => $value) {
            $type = self::HINTS[$key] ?? null;
            if ($type === null || ! is_string($value) || mb_strlen(trim($value)) < 3) {
                continue;
            }
            foreach ($blocks as $block) {
                $text = (string) $block['text'];
                $id = (string) $block['id'];
                array_push($spans, ...match ($type) {
                    'full_name' => $this->names($value, $text, $id),
                    'phone_number' => $this->phone($value, $text, $id),
                    default => $this->literal($value, $text, $id, $type),
                });
            }
        }

        return $spans;
    }

    /** @return list<array<string, mixed>> */
    private function names(string $fullName, string $text, string $id): array
    {
        $normal = trim(preg_replace('/\s+/u', ' ', $fullName));
        $parts = array_values(array_filter(explode(' ', $normal), fn ($p) => trim($p, '.,') !== ''));
        if (count($parts) < 2) {
            return [];
        }
        $first = trim($parts[0], '.,');
        $last = trim(end($parts), '.,');
        if (mb_strlen($first) < 2 || mb_strlen($last) < 2) {
            return [];
        }
        $initial = mb_substr($first, 0, 1);
        $forms = array_values(array_unique([$normal, "{$first} {$last}", "{$last}, {$first}", "{$initial}. {$last}", "{$initial} {$last}"]));
        // Longest first, so "Ada King Lovelace" is taken whole before "Ada Lovelace" could leave "King" behind.
        usort($forms, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        $spans = [];
        $taken = [];
        foreach ($forms as $form) {
            $flexible = str_replace('\ ', '\s+', preg_quote($form, '/'));
            foreach (RuleDetector::spans('/(?<![\p{L}])'.$flexible.'(?![\p{L}])/iu', $text, $id, 'full_name', 1.0, self::TIER) as $span) {
                if (! $this->overlaps($span, $taken)) {
                    $spans[] = $taken[] = $span;
                }
            }
        }
        $honorific = '/\b(?:'.self::HONORIFICS.')\.?\s+'.preg_quote($last, '/').'(?![\p{L}])/iu';
        foreach (RuleDetector::spans($honorific, $text, $id, 'person', 1.0, self::TIER) as $span) {
            if (! $this->overlaps($span, $taken)) {
                $spans[] = $taken[] = $span;
            }
        }
        // Document order, whatever order the forms were tried in.
        usort($spans, fn ($a, $b) => $a['start'] <=> $b['start']);

        return $spans;
    }

    /** Any spacing, brackets or dots, with or without the country code: "+1 (555) 019-9000" is "5550199000". */
    private function phone(string $known, string $text, string $id): array
    {
        $want = preg_replace('/\D+/', '', $known);
        if (strlen($want) < 7) {
            return [];
        }
        $out = [];
        foreach (RuleDetector::spans('/(?<![\w\/])\+?\(?\d[\d\s().\-]{5,}\d(?![\w\/])/u', $text, $id, 'phone_number', 1.0, self::TIER) as $span) {
            $digits = preg_replace('/\D+/', '', $span['text']);
            $tail = min(strlen($want), strlen($digits), 10);
            if ($digits === $want || ($tail >= 7 && substr($digits, -$tail) === substr($want, -$tail) && abs(strlen($digits) - strlen($want)) <= 3)) {
                $out[] = $span;
            }
        }

        return $out;
    }

    private function literal(string $value, string $text, string $id, string $type): array
    {
        $flexible = str_replace('\ ', '\s+', preg_quote(trim($value), '/'));

        return RuleDetector::spans('/(?<![\w])'.$flexible.'(?![\w])/iu', $text, $id, $type, 1.0, self::TIER);
    }

    private function overlaps(array $span, array $taken): bool
    {
        foreach ($taken as $t) {
            if ($t['block_id'] === $span['block_id'] && $span['start'] < $t['end'] && $t['start'] < $span['end']) {
                return true;
            }
        }

        return false;
    }
}
