<?php

namespace Tests\Redaction;

use PHPUnit\Framework\TestCase;
use Shirahcan\AiClient\Redaction\TextAnonymizer;
use Shirahcan\AiClient\Redaction\TextEdits;

/** 1.145.0: the document anonymizer's rules on text a product already holds. */
class TextAnonymizerTest extends TestCase
{
    private const NAMELESS = ['preset' => 'resume_standard', 'names' => ['action' => 'replace', 'value' => 'the candidate']];

    private function clean(string $text, array $policy = ['preset' => 'resume_standard'], array $hints = []): string
    {
        return (new TextAnonymizer)->text($text, $policy, $hints)->text;
    }

    public function test_text_is_tidied_exactly_as_the_files_are(): void
    {
        $cases = json_decode((string) file_get_contents(__DIR__.'/../fixtures/redaction_cleanup.json'), true);
        $this->assertGreaterThan(300, count($cases));
        foreach ($cases as $i => $c) {
            $this->assertSame($c['want'], TextEdits::apply($c['text'], $c['edits']), "Case {$i}: ".json_encode($c, JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_a_resume_loses_its_contacts_and_keeps_its_lines(): void
    {
        $text = "Ada King Lovelace\nToronto, ON M5V 2T6 | ada@example.com | +1 (555) 019-9000\n\nEXPERIENCE\nLead Welder, Acme Builders\n- Ada Lovelace led 12 people.";

        $this->assertSame("Ada L.\nToronto, ON\n\nEXPERIENCE\nLead Welder, Acme Builders\n- Ada L. led 12 people.",
            $this->clean($text, hints: ['full_name' => 'Ada King Lovelace']));
        $this->assertSame("The candidate\nToronto, ON\n\nEXPERIENCE\nLead Welder, Acme Builders\n- The candidate led 12 people.",
            $this->clean($text, self::NAMELESS, ['full_name' => 'Ada King Lovelace']));
    }

    public function test_a_denied_employer_reads_as_the_callers_words(): void
    {
        $policy = ['customDenyList' => [['text' => 'Acme Builders', 'replacement' => 'a construction company'], ['text' => 'Acme', 'replacement' => 'a company'], 'Grace Hill']];
        $clean = (new TextAnonymizer)->text("Acme Builders hired me. I joined the Acme Builders team, then Acme's yard. Referee: Grace Hill.", $policy);

        $this->assertSame("A construction company hired me. I joined a construction company team, then a company's yard.", $clean->text);
        $this->assertSame(['deny', 'deny', 'deny', 'omit'], array_column($clean->found, 'action'));
        $this->assertSame('Grace Hill', $clean->found[3]['original']);
    }

    public function test_a_line_of_skills_under_a_contact_word_is_work(): void
    {
        $text = "Mobile: Swift, Kotlin\nEmail: campaign design\nPhone - customer support";
        $this->assertSame($text, $this->clean($text));
        $this->assertSame('Welder', $this->clean("Mobile: 0803 555 0199\nWelder\nEmail: ada (at) example"));
    }

    public function test_addresses_are_found_however_they_are_capitalised(): void
    {
        $this->assertSame('Lagos', $this->clean('12 BAKER STREET, Lagos'));
        $this->assertSame('Lagos', $this->clean('12 baker street, Lagos'));
        $this->assertSame('Toronto', $this->clean('Toronto m5v 2t6'));
        $prose = '5 years on the road. Ran 3 sites in close contact with 2 crews. Nurse at Grace Hospital on Baker Street.';
        $this->assertSame($prose, $this->clean($prose, self::NAMELESS, ['full_name' => 'Grace Baker']));
    }

    public function test_cleaning_twice_changes_nothing_more(): void
    {
        $once = $this->clean("Ada Lovelace | ada@example.com\nDOB: 06/06/1988; Sex: F\nWelder", self::NAMELESS, ['full_name' => 'Ada Lovelace']);
        $this->assertSame("The candidate\n\nWelder", $once);
        $this->assertSame($once, $this->clean($once, self::NAMELESS, ['full_name' => 'Ada Lovelace']));
        $this->assertSame('', $this->clean("  \n"));
    }

    public function test_a_name_over_two_lines_or_with_wide_gaps_is_still_found(): void
    {
        $policy = self::NAMELESS + ['customDenyList' => [['text' => 'Acme Builders', 'replacement' => 'a company']]];
        $this->assertSame("The candidate\nWelder at a company, Lagos",
            $this->clean("KWAME     MENSAH\nWelder at Acme\nBuilders, Lagos", $policy, ['full_name' => 'Kwame Mensah']));
    }
}
