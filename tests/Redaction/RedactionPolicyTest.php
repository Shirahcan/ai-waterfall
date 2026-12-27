<?php

namespace Tests\Redaction;

use Shirahcan\AiClient\Redaction\RedactionPolicy;
use Shirahcan\AiClient\Redaction\RedactionTransformer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Phase 01 of plan document-anonymizer-2026-12-20: what happens to each personal detail. */
class RedactionPolicyTest extends TestCase
{
    private function apply(RedactionPolicy $policy, string $type, string $text): string
    {
        return (new RedactionTransformer('doc-salt'))->transform($type, $text, $policy->ruleFor($type));
    }

    public function test_resume_standard_shortens_names_the_way_the_owner_set(): void
    {
        $p = RedactionPolicy::standard();
        $this->assertSame('John D.', $this->apply($p, 'full_name', 'John Doe'));
        $this->assertSame('JOHN D.', $this->apply($p, 'full_name', 'JOHN DOE'));
        // Owner 2026-12-20: only the first given name is kept (the spec said "Mary Jane W"); the full stop is default.
        $this->assertSame('Mary W.', $this->apply($p, 'full_name', 'Mary Jane Watson'));
        $this->assertSame('John D.', $this->apply($p, 'full_name', 'John Michael Doe'));
        $this->assertSame('Sarah S.', $this->apply($p, 'full_name', 'Sarah Smith-Jones'));
        $this->assertSame('Dr. John D.', $this->apply($p, 'full_name', 'Dr. John Doe'));
        $this->assertSame('John D.', $this->apply($p, 'full_name', 'John Doe Jr.'));
        $this->assertSame('D., John', $this->apply($p, 'full_name', 'Doe, John'));
        $this->assertSame('Mr. D.', $this->apply($p, 'person', 'Mr. Doe'));
        $this->assertSame('john d.', $this->apply($p, 'full_name', 'john doe'));
    }

    public function test_resume_standard_omits_contacts_ids_and_the_prohibited_grounds_and_keeps_the_place(): void
    {
        $p = RedactionPolicy::standard();
        foreach (['email' => 'john@example.com', 'phone_number' => '+1 555-0199', 'street_address' => '3 Yaya Arando St',
            'social_url' => 'linkedin.com/in/jdoe', 'date_of_birth' => '06/06/1988', 'gender' => 'Male',
            'marital_status' => 'Married', 'religion' => 'Christian', 'nationality' => 'Nigerian', 'age' => '37',
            'passport_number' => 'A12345678', 'postal_code' => 'M5V 2T6'] as $type => $value) {
            $this->assertSame('', $this->apply($p, $type, $value), $type);
        }
        $this->assertSame('Toronto', $this->apply($p, 'city', 'Toronto'));
        $this->assertSame('ON', $this->apply($p, 'state_or_region', 'ON'));
        $this->assertSame('Shopify', $this->apply($p, 'company_name', 'Shopify'));
        $this->assertSame('', $this->apply($p, 'other', 'anything unrecognised'), 'an unknown type is omitted, never kept');
        $this->assertSame('omit', $p->headshot);
        $this->assertTrue($p->scrubMetadata && $p->scrubHyperlinks);
    }

    public function test_strict_blind_replaces_names_and_omits_location(): void
    {
        $p = RedactionPolicy::fromArray(['preset' => 'strict_blind']);
        $this->assertSame('[Candidate]', $this->apply($p, 'full_name', 'John Doe'));
        $this->assertSame('', $this->apply($p, 'city', 'Toronto'));
        $this->assertSame('', $this->apply($p, 'country', 'Canada'));
    }

    public function test_names_styles_every_name_type_per_call(): void
    {
        $p = RedactionPolicy::fromArray(['preset' => 'resume_standard', 'names' => ['includeDot' => false, 'keepMiddleName' => true]]);
        $this->assertSame('Mary Jane W', $this->apply($p, 'full_name', 'Mary Jane Watson'));
        $this->assertSame('Mr. W', $this->apply($p, 'person', 'Mr. Watson'));
        $this->assertSame('W', $this->apply($p, 'last_name', 'Watson'));

        $partial = RedactionPolicy::fromArray(['rules' => ['full_name' => ['includeDot' => false]]]);
        $this->assertSame('Mary W', $this->apply($partial, 'full_name', 'Mary Jane Watson'), 'an override without an action keeps the preset\'s');
        $this->assertSame('Mr. W.', $this->apply($partial, 'person', 'Mr. Watson'), 'other name types keep the default');
    }

    public function test_overrides_merge_over_a_preset(): void
    {
        $p = RedactionPolicy::fromArray(['preset' => 'resume_standard', 'rules' => [
            'full_name' => ['action' => 'initial_last_name', 'includeDot' => false],
            'city' => ['action' => 'omit'],
        ]]);
        $this->assertSame('John D', $this->apply($p, 'full_name', 'John Doe'));
        $this->assertSame('', $this->apply($p, 'city', 'Toronto'));
        $this->assertFalse($p->ruleFor('full_name')['keepMiddleName'], 'the preset\'s other options are kept');

        $middle = RedactionPolicy::fromArray(['preset' => 'custom', 'rules' => [
            'full_name' => ['action' => 'initial_last_name', 'keepMiddleName' => true, 'preserveHyphenInitials' => true]]]);
        $this->assertSame('Mary Jane W.', $this->apply($middle, 'full_name', 'Mary Jane Watson'));
        $this->assertSame('Sarah S.-J.', $this->apply($middle, 'full_name', 'Sarah Smith-Jones'));
    }

    public function test_the_other_actions(): void
    {
        $t = new RedactionTransformer('doc-salt');
        $this->assertSame('J.D.', $t->transform('full_name', 'John Doe', ['action' => 'initials_only']));
        $this->assertSame('j***@g***.com', $t->transform('email', 'john.doe@gmail.com', ['action' => 'mask']));
        $token = $t->transform('full_name', 'John Doe', ['action' => 'hash_token']);
        $this->assertMatchesRegularExpression('/^CAND-[0-9A-F]{4}$/', $token);
        $this->assertSame($token, $t->transform('person', 'john  doe', ['action' => 'hash_token']), 'same person, same token');
        $this->assertNotSame($token, (new RedactionTransformer('other-doc'))->transform('full_name', 'John Doe', ['action' => 'hash_token']));
    }

    public function test_a_lone_surname_later_follows_the_full_name(): void
    {
        $t = new RedactionTransformer('s');
        $rule = RedactionPolicy::standard()->ruleFor('full_name');
        $this->assertSame(['Doe' => 'D.'], $t->surnameMappings('John Doe', $rule));
        $this->assertSame([], $t->surnameMappings('Madonna', $rule));
    }

    public function test_allow_and_deny_lists_and_a_canonical_form(): void
    {
        $p = RedactionPolicy::fromArray(['customAllowList' => ['AWS', ' React '], 'customDenyList' => ['Project Falcon']]);
        $this->assertTrue($p->isAllowed('aws'));
        $this->assertTrue($p->isAllowed('React'));
        $this->assertTrue($p->isDenied('project falcon'));
        $this->assertSame(
            RedactionPolicy::fromArray(['customAllowList' => ['React', 'AWS']])->toArray()['customAllowList'],
            RedactionPolicy::fromArray(['customAllowList' => ['AWS', 'React']])->toArray()['customAllowList'],
        );
    }

    public function test_a_denied_value_carries_the_callers_words_beats_a_kept_type_and_survives_the_stored_round_trip(): void
    {
        $in = ['customDenyList' => ['Project Falcon', ['text' => 'Acme Builders', 'replacement' => 'a construction company']]];
        $t = new RedactionTransformer('s');
        foreach ([RedactionPolicy::fromArray($in), RedactionPolicy::fromArray(RedactionPolicy::fromArray($in)->toArray())] as $p) {
            // resume_standard KEEPS employers; found by the AI first, the span's first tier is "ai".
            $acme = ['type' => 'company_name', 'text' => 'Acme Builders', 'tier' => 'ai', 'tiers' => ['ai', 'deny_list']];
            $this->assertSame('a construction company', $p->replacementFor($acme, $t));
            $this->assertSame('deny', $p->actionFor($acme, 'a construction company'));
            $this->assertSame('', $p->replacementFor(['type' => 'other', 'text' => 'project falcon', 'tier' => 'deny_list'], $t));
            $this->assertNull($p->replacementFor(['type' => 'company_name', 'text' => 'Deloitte', 'tier' => 'ai'], $t), 'other employers keep');
            $this->assertSame('a construction company Ltd', $p->replacementFor(['type' => 'company_name', 'text' => 'Acme Builders Ltd', 'tier' => 'ai', 'tiers' => ['ai', 'deny_list']], $t), 'a kept type: only the denied piece');
        }

        // MployNow denies the surname ("Watson" -> "W."); the AI finds the whole name: it is still "Mary W.", never nothing.
        $p = RedactionPolicy::fromArray(['customDenyList' => [['text' => 'Watson', 'replacement' => 'W.']]]);
        $this->assertSame('Mary W.', $p->replacementFor(['type' => 'full_name', 'text' => 'Mary Watson', 'tier' => 'ai', 'tiers' => ['ai', 'deny_list']], $t));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badPolicies(): iterable
    {
        yield 'unknown preset' => [['preset' => 'lenient'], 'Unknown preset'];
        yield 'unknown entity' => [['rules' => ['shoe_size' => ['action' => 'omit']]], 'Unknown entity type "shoe_size"'];
        yield 'no action inherits the preset\'s, whose options still apply' => [['rules' => ['email' => ['includeDot' => true]]], '"includeDot" is not an option of omit'];
        yield 'names not an object' => [['names' => 'short'], '"names" must be an object'];
        yield 'deny item without text' => [['customDenyList' => [['replacement' => 'x']]], 'strings or {"text", "replacement"}'];
        yield 'foreign option' => [['rules' => ['email' => ['action' => 'omit', 'includeDot' => true]]], '"includeDot" is not an option of omit'];
        yield 'wrong type' => [['rules' => ['email' => ['action' => 'mask', 'visibleStart' => '2']]], 'must be a int'];
        yield 'replace without value' => [['rules' => ['full_name' => ['action' => 'replace']]], 'needs a value'];
        yield 'bad headshot' => [['headshotAction' => 'pixelate'], 'headshotAction must be'];
    }

    /** @dataProvider badPolicies */
    #[\PHPUnit\Framework\Attributes\DataProvider('badPolicies')]
    public function test_a_malformed_policy_is_refused_by_name(array $policy, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        RedactionPolicy::fromArray($policy);
    }
}
