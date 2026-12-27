<?php

namespace Shirahcan\AiClient\Redaction;

/**
 * Personal details taken out of TEXT a product already holds, by the same policy, detectors and tidying as the document
 * anonymizer uses on a file (1.145.0). So a resume's pages and its text never disagree about what is private.
 *
 * No AI and no network: it answers inside a page's request, and nothing leaves the product. It finds what the caller
 * knows about the person (hints), what always looks personal (contacts, links, addresses, "Date of birth: ..."), and
 * what the caller denies, each with the caller's own words for it.
 *
 * ⚠ IT CANNOT KNOW A NAME NOBODY TOLD IT. A referee, or an employer, has to be on `customDenyList`:
 * {@see \Shirahcan\AiClient\AiDocuments::privateDetails()} reads a text for those.
 */
final class TextAnonymizer
{
    private const ARTICLE = '(?:the|a|an|our|le|la|les|un|une)';

    public function __construct(
        private readonly KnownValueMatcher $known = new KnownValueMatcher,
        private readonly RuleDetector $rules = new RuleDetector,
    ) {}

    /**
     * @param  array<string, mixed>  $policy  as for {@see \Shirahcan\AiClient\AiAnonymizer::submit()}
     * @param  array<string, string>  $hints  `{full_name, email, phone, ...}`
     */
    public function text(string $text, array $policy = ['preset' => 'resume_standard'], array $hints = []): CleanText
    {
        if (trim($text) === '') {
            return new CleanText('');
        }
        $policy = RedactionPolicy::fromArray($policy);
        $block = [['id' => 't', 'text' => $text]];
        $spans = [...$this->known->find($block, $hints), ...$this->rules->find($block), ...self::denied($block, $policy)];
        $spans = array_values(array_filter($spans, fn ($s) => $s['tier'] === 'deny_list' || ! $policy->isAllowed($s['text'])));
        $transformer = new RedactionTransformer(hash('sha256', $text));

        $edits = [];
        $found = [];
        foreach (SpanMerger::merge($spans) as $span) {
            $say = $policy->replacementFor($span, $transformer);
            if ($say === null) {
                continue;
            }
            $found[] = ['type' => $span['type'], 'original' => $span['text'], 'replacement' => $say, 'action' => $policy->actionFor($span, $say)];
            $edits[] = self::fitted($text, $span, $say, in_array($policy->actionFor($span, $say), ['deny', 'replace'], true));
        }

        return new CleanText(TextEdits::apply($text, $edits), $found);
    }

    /**
     * Every place a denied text is written. Also what ai-service's detector runs over a file's blocks.
     *
     * @param  list<array{id: string, text: string}>  $blocks
     * @return list<array<string, mixed>>
     */
    public static function denied(array $blocks, RedactionPolicy $policy): array
    {
        $spans = [];
        foreach ($blocks as $block) {
            foreach ($policy->denyList as $denied) {
                array_push($spans, ...RuleDetector::spans('/(?<![\w])'.RuleDetector::loose($denied).'(?![\w])/iu',
                    (string) $block['text'], (string) $block['id'], 'other', 1.0, 'deny_list'));
            }
        }

        return $spans;
    }

    /**
     * The words put in, made to read: "the Acme team" is "a company team", never "the a company team", and a phrase
     * that opens a sentence or a line is written with a capital.
     *
     * @return array{start: int, end: int, replacement: string}
     */
    private static function fitted(string $text, array $span, string $say, bool $words): array
    {
        $start = $span['start'];
        $before = mb_substr($text, 0, $start);
        if ($say !== '' && preg_match('/^'.self::ARTICLE.'\s/iu', $say) === 1 && preg_match('/(?<![\w])'.self::ARTICLE.'\s+$/iu', $before, $m) === 1) {
            $start -= mb_strlen($m[0]);
            $before = mb_substr($before, 0, $start);
        }
        // Only words of the caller's own; a name shortened from the text keeps the case it was written in.
        if ($words && preg_match('/^\p{Ll}/u', $say) === 1
            && preg_match('/(?:^|[.!?]["\'’)\]]?\s+|\R[\s>*•\-–]*)$/u', $before) === 1) {
            $say = mb_strtoupper(mb_substr($say, 0, 1)).mb_substr($say, 1);
        }

        return ['start' => $start, 'end' => $span['end'], 'replacement' => $say];
    }
}
