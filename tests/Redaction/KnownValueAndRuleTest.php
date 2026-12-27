<?php

namespace Tests\Redaction;

use Shirahcan\AiClient\Redaction\KnownValueMatcher;
use Shirahcan\AiClient\Redaction\RuleDetector;
use PHPUnit\Framework\TestCase;

/** Phase 02 of plan document-anonymizer-2026-12-20: known values + the rules tier. */
class KnownValueAndRuleTest extends TestCase
{
    /** @return list<string> "type:text" per span, for readable assertions */
    private function found(array $spans): array
    {
        return array_map(fn ($s) => $s['type'].':'.$s['text'], $spans);
    }

    private function block(string $text, string $id = 'b1'): array
    {
        return [['id' => $id, 'text' => $text]];
    }

    public function test_a_nigerian_style_personal_details_header_loses_every_value(): void
    {
        $text = "PERSONAL DATA\nDate of Birth: 06/06/1988; Gender: Male; Marital Status: Married; Religion: Christian; "
            ."State of Origin: Lagos; Address: 3 Yaya Arando Street, Ikeja\nCAREER OBJECTIVE\nTo lead a sales team.";
        $found = $this->found((new RuleDetector)->find($this->block($text)));

        foreach (['date_of_birth:Date of Birth: 06/06/1988', 'gender:Gender: Male', 'marital_status:Marital Status: Married',
            'religion:Religion: Christian', 'nationality:State of Origin: Lagos',
            'street_address:Address: 3 Yaya Arando Street, Ikeja'] as $want) {
            $this->assertContains($want, $found);
        }
        foreach ($found as $f) {
            $this->assertStringNotContainsString('CAREER', $f);
            $this->assertStringNotContainsString('sales team', $f);
        }
    }

    public function test_a_label_word_inside_prose_is_left_alone(): void
    {
        $spans = (new RuleDetector)->find($this->block('Managed the mobile team. Built phone-based support for age verification.'));
        $this->assertSame([], $spans);
    }

    public function test_contacts_links_and_postal_codes(): void
    {
        $text = 'Toronto, ON M5V 2T6 | john.doe@example.com | +1 (555) 019-9000 | linkedin.com/in/jdoe | https://jdoe.dev | Austin, TX 78701';
        $found = $this->found((new RuleDetector)->find($this->block($text)));

        $this->assertContains('postal_code:M5V 2T6', $found);
        $this->assertContains('email:john.doe@example.com', $found);
        $this->assertContains('phone_number:+1 (555) 019-9000', $found);
        $this->assertContains('social_url:linkedin.com/in/jdoe', $found);
        $this->assertContains('website_url:https://jdoe.dev', $found);
        $this->assertContains('postal_code:78701', $found);
        $this->assertNotContains('city:Toronto', $found);
    }

    public function test_years_salaries_and_date_ranges_are_not_phones(): void
    {
        $spans = (new RuleDetector)->find($this->block('2019 - 2023 Sales Lead, raised revenue 1,250,000 in 2021'));
        $this->assertSame([], array_values(array_filter($spans, fn ($s) => $s['type'] === 'phone_number')));
    }

    public function test_offsets_are_characters_not_bytes(): void
    {
        $text = 'Zoë Ðoe · zoe@example.com';
        $span = (new RuleDetector)->find($this->block($text))[0];
        $this->assertSame('zoe@example.com', mb_substr($text, $span['start'], $span['end'] - $span['start']));
    }

    public function test_a_known_phone_matches_in_every_spelling(): void
    {
        $blocks = [['id' => 'a', 'text' => 'Call +1 (555) 019-9000'], ['id' => 'b', 'text' => 'or 555.019.9000'],
            ['id' => 'c', 'text' => 'or 5550199000'], ['id' => 'd', 'text' => 'not 555.019.9999']];
        $spans = (new KnownValueMatcher)->find($blocks, ['phone' => '+15550199000']);

        $this->assertSame(['a', 'b', 'c'], array_column($spans, 'block_id'));
        $this->assertSame('known', $spans[0]['tier']);
        $this->assertSame(1.0, $spans[0]['confidence']);
    }

    public function test_a_known_name_is_found_in_its_written_forms_but_never_alone(): void
    {
        $text = 'ADA KING LOVELACE. Ada Lovelace led the team. Ms. Lovelace was promoted. Lovelace, Ada wrote it. '
            .'A. Lovelace signed. She joined Ada Health and Lovelace Labs.';
        $found = $this->found((new KnownValueMatcher)->find($this->block($text), ['full_name' => 'Ada King Lovelace']));

        // In document order; "Ada Health" and "Lovelace Labs" (a lone name part) are not touched.
        $this->assertSame(['full_name:ADA KING LOVELACE', 'full_name:Ada Lovelace', 'person:Ms. Lovelace',
            'full_name:Lovelace, Ada', 'full_name:A. Lovelace'], $found);
    }

    public function test_a_known_email_ignores_case_and_unknown_hints_are_ignored(): void
    {
        $spans = (new KnownValueMatcher)->find($this->block('Mail JOHN@Example.com today'), ['email' => 'john@example.com', 'shoe' => 'x']);
        $this->assertSame(['email:JOHN@Example.com'], $this->found($spans));
    }
}
