<?php

namespace Shirahcan\AiClient\Redaction;

/** Overlapping detections made one, so every stretch of text is decided once (1.145.0; from ai-service's PiiDetector). */
final class SpanMerger
{
    /** When two spans overlap, the one higher here names the merged span. */
    private const SPECIFICITY = ['date_of_birth', 'email', 'phone_number', 'social_url', 'website_url', 'passport_number',
        'national_id_number', 'tax_id', 'government_id', 'street_address', 'postal_code', 'full_name', 'person',
        'last_name', 'first_name', 'age', 'gender', 'marital_status', 'religion', 'nationality', 'company_name',
        'city', 'state_or_region', 'country', 'other'];

    /**
     * One span per stretch of text: overlapping spans become their union, named by the most sensitive type among them.
     *
     * @param  list<array<string, mixed>>  $spans
     * @return list<array<string, mixed>>
     */
    public static function merge(array $spans): array
    {
        usort($spans, fn ($a, $b) => [$a['block_id'], $a['start'], -$a['end']] <=> [$b['block_id'], $b['start'], -$b['end']]);
        $out = [];
        foreach ($spans as $span) {
            $last = $out === [] ? null : $out[array_key_last($out)];
            if ($last !== null && $last['block_id'] === $span['block_id'] && $span['start'] < $last['end']) {
                $merged = $last;
                if ($span['end'] > $last['end']) {
                    // Partial overlap: widen to the union. The text is rebuilt from start/end.
                    $merged['text'] = $last['text'].mb_substr($span['text'], $last['end'] - $span['start']);
                    $merged['end'] = $span['end'];
                }
                $merged['type'] = self::moreSpecific($last, $span);
                $merged['confidence'] = max($last['confidence'], $span['confidence']);
                $merged['tiers'] = array_values(array_unique([...($last['tiers'] ?? [$last['tier']]), $span['tier']]));
                $out[array_key_last($out)] = $merged;

                continue;
            }
            $span['tiers'] = [$span['tier']];
            $out[] = $span;
        }

        return $out;
    }

    /**
     * The more sensitive type names the merged span, never the wider one: a model that calls "Toronto, ON M5V 2T6" a
     * city must not let the postal code inside it inherit the city's "keep". Kept types (places, employers) rank last.
     */
    private static function moreSpecific(array $a, array $b): string
    {
        $ra = array_search($a['type'], self::SPECIFICITY, true);
        $rb = array_search($b['type'], self::SPECIFICITY, true);

        return ($ra === false ? 99 : $ra) <= ($rb === false ? 99 : $rb) ? $a['type'] : $b['type'];
    }
}
