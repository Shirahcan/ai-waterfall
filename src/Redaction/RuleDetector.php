<?php

namespace Shirahcan\AiClient\Redaction;

/**
 * The free, always-on detection tier: patterns that are personal whatever the document. From MployNow's resume rules
 * (verified on live CVs 2026-07-23). ⚠ ONE COPY (1.145.0): ai-service's document anonymizer and every product's text
 * cleaning ({@see TextAnonymizer}) run this class, so a resume's pages and its text hide the same things. A change
 * here reaches ai-service only when its kit pin moves; bump its AnonymizeController::CACHE_VERSION then.
 *
 * A span is `{block_id, start, end, text, type, confidence, tier}`, with start/end in CHARACTERS (code points) of
 * the block's text, the unit the Python patchers index by.
 *
 * "Label: value" personal-details headers ("Gender: Male; DOB: 06/06/1988") are one span from the label to the
 * next `;` or line end, typed by the label, so omitting it leaves no orphaned "Gender:" behind. Prohibited grounds
 * under Canadian human-rights law (DOB, age, gender, marital status, religion, origin) are among them.
 */
final class RuleDetector
{
    public const TIER = 'regex';

    /** Label words -> the entity type of the whole "Label: value" span. */
    private const LABELS = [
        'date_of_birth' => ['D\.?O\.?B', 'Date of Birth', 'Birth ?date'],
        'age' => ['Age'],
        'gender' => ['Gender', 'Sex'],
        'marital_status' => ['Marital Status', 'Marital'],
        'religion' => ['Religion'],
        'nationality' => ['State of Origin', 'Nationality', 'Place of Birth', 'Country of Origin'],
        'street_address' => ['Home Address', 'Residential Address', 'Contact Address', 'Permanent Address', 'Address'],
        'phone_number' => ['Telephone', 'Tel', 'Phone', 'Mobile', 'Cell', 'WhatsApp'],
        'email' => ['E-?Mail'],
    ];

    /**
     * What the value after a label must hold before the whole line counts as that detail: a skills line such as
     * "Mobile: Swift, Kotlin" or "Email: campaign design" is work, not a way to reach somebody.
     */
    private const VALUE_MUST = [
        'phone_number' => '/(?:\d\D*){5}/u',
        'email' => '/@|\(at\)|\[at\]|\bat\b.*\bdot\b/iu',
    ];

    private const STREETS = ['Street', 'St', 'Avenue', 'Ave', 'Road', 'Rd', 'Boulevard', 'Blvd', 'Drive', 'Dr', 'Lane', 'Ln',
        'Court', 'Ct', 'Close', 'Crescent', 'Cres', 'Way', 'Terrace', 'Place', 'Pl', 'Parkway', 'Pkwy', 'Highway', 'Hwy'];

    private const SOCIAL_HOSTS = 'linkedin\.com|github\.com|gitlab\.com|twitter\.com|x\.com|facebook\.com|instagram\.com|tiktok\.com|behance\.net|dribbble\.com|medium\.com|wa\.me|t\.me';

    /**
     * @param  list<array{id: string, text: string}>  $blocks
     * @return list<array<string, mixed>>
     */
    public function find(array $blocks): array
    {
        $spans = [];
        foreach ($blocks as $block) {
            $id = (string) $block['id'];
            $text = (string) $block['text'];
            if (trim($text) === '') {
                continue;
            }
            foreach (self::LABELS as $type => $words) {
                // A hyphen counts as the separator only with a space after it, so "Phone-based support" survives.
                $pattern = '/(?:^|(?<=[;.|•]))\s*\K\b(?:'.implode('|', $words).')\b\s*(?::|-(?=\s))\s*[^;\n|•]*[^;\n|•\s]/imu';
                array_push($spans, ...array_values(array_filter(self::spans($pattern, $text, $id, $type, 0.95),
                    fn ($s) => ! isset(self::VALUE_MUST[$type]) || preg_match(self::VALUE_MUST[$type], $s['text']) === 1)));
            }
            array_push($spans, ...self::spans('/[\w.+\-]+@[\w\-]+(?:\.[\w\-]+)+/u', $text, $id, 'email', 1.0));
            array_push($spans, ...self::spans('/\b(?:https?:\/\/)?(?:www\.)?(?:'.self::SOCIAL_HOSTS.')\/[^\s,;)|•]+/iu', $text, $id, 'social_url', 1.0));
            array_push($spans, ...self::spans('/\bhttps?:\/\/[^\s,;)|•]+|\bwww\.[\w\-]+(?:\.[\w\-]+)+(?:\/[^\s,;)|•]*)?/iu', $text, $id, 'website_url', 0.9));
            array_push($spans, ...$this->phones($text, $id));
            // Canadian postal codes (A1A 1A1); a US ZIP only after a state code, so a year or a salary is never eaten.
            array_push($spans, ...self::spans('/\b[ABCEGHJ-NPRSTVXY]\d[ABCEGHJ-NPRSTV-Z][ -]?\d[ABCEGHJ-NPRSTV-Z]\d\b/iu', $text, $id, 'postal_code', 0.95));
            array_push($spans, ...self::spans('/\b[A-Z]{2}\s+\K\d{5}(?:-\d{4})?\b/u', $text, $id, 'postal_code', 0.8));
            // "12 Baker Street", "12 BAKER STREET"; written all in lower case only when nothing but a street reads so.
            $unit = '(?:[,\s]+(?i:Apt|Apartment|Suite|Ste|Unit|Flat)\.?\s*[\w\-]+)?';
            $street = implode('|', [...self::STREETS, ...array_map('strtoupper', self::STREETS)]);
            array_push($spans, ...self::spans('/\b\d{1,5}\s+[A-Z][\w\'\-]*(?:\s+[A-Z][\w\'\-]*){0,3}\s+(?:'.$street.')\b\.?'.$unit.'/u',
                $text, $id, 'street_address', 0.85));
            array_push($spans, ...self::spans('/\b\d{1,5}\s+[a-z][a-z\'\-]+(?:\s+[a-z][a-z\'\-]+)?\s+(?:street|avenue|boulevard|crescent)\b'.$unit.'/u',
                $text, $id, 'street_address', 0.8));
        }

        return $spans;
    }

    /** Phone numbers: 10+ digits, or 8+ when written with a leading "+" (international). */
    private function phones(string $text, string $id): array
    {
        $out = [];
        foreach (self::spans('/(?<![\w\/])\+?\(?\d[\d\s().\-]{6,}\d(?![\w\/])/u', $text, $id, 'phone_number', 0.9) as $span) {
            $digits = preg_replace('/\D+/', '', $span['text']);
            $international = str_starts_with(ltrim($span['text'], '('), '+');
            // A date range ("2019 - 2023") or a year list is not a phone.
            if (preg_match('/^(19|20)\d{2}\s*[-–]\s*(19|20)\d{2}$/', trim($span['text'])) === 1) {
                continue;
            }
            if (strlen($digits) >= 10 || ($international && strlen($digits) >= 8)) {
                $out[] = $span;
            }
        }

        return $out;
    }

    /**
     * A text as a pattern that also finds it written over two lines or with wide gaps: a PDF's own spacing, and what a
     * laid-out resume gives ("Kwame    Mensah"). ⚠ preg_quote() leaves a space as it is, so it has to be done here.
     */
    public static function loose(string $text): string
    {
        return implode('\s+', array_map(fn ($w) => preg_quote($w, '/'), preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []));
    }

    /**
     * Every match of a pattern in a block, as spans with CHARACTER offsets (preg reports bytes).
     *
     * @return list<array<string, mixed>>
     */
    public static function spans(string $pattern, string $text, string $blockId, string $type, float $confidence, string $tier = self::TIER): array
    {
        if (preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        $out = [];
        foreach ($m[0] as [$found, $byte]) {
            if (trim($found) === '') {
                continue;
            }
            $start = mb_strlen(substr($text, 0, $byte));
            $out[] = ['block_id' => $blockId, 'start' => $start, 'end' => $start + mb_strlen($found), 'text' => $found,
                'type' => $type, 'confidence' => $confidence, 'tier' => $tier];
        }

        return $out;
    }
}
