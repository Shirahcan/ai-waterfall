<?php

namespace Shirahcan\AiClient\Laravel\TranslationPacks;

use InvalidArgumentException;

/**
 * Who may translate a document for one authority, and what has to come with it (1.127.0). DATA THE PRODUCT'S OWN ADMINS
 * EDIT, with where it was read and when: this package knows no authority's rule, and a product with none configured
 * cannot ask for a translation. `fromArray()` refuses a rule that does not say enough, naming everything missing.
 *
 * `{document}`, `{from}` and `{to}` in the declaration's words become the document's name and the two languages. When the
 * document's language is not known, `{from}` is "the language named below" and the declaration asks for it (1.131.0).
 */
final class TranslationRule
{
    /** A sworn statement has to come with the translation. */
    public const REQUIRED = 'required';

    public const NOT_NEEDED = 'not_needed';

    /** This kind of translator is not accepted at all. */
    public const REFUSED = 'refused';

    /** What a translator can say they are. */
    public const STANDINGS = ['certified_here', 'certified_elsewhere', 'not_certified'];

    /**
     * @param  list<array{key: string, label: string}>  $barred  who may not translate, as a person would say it
     * @param  array<string, string>  $affidavit  by standing: REQUIRED, NOT_NEEDED or REFUSED
     * @param  list<string>  $notes  what a translator must know before starting
     * @param  list<string>  $declaration  what they sign, one paragraph each
     */
    private function __construct(
        public readonly string $authority,
        public readonly string $country,
        public readonly string $sourceUrl,
        public readonly string $readOn,
        public readonly array $languages,
        public readonly array $barred,
        public readonly array $affidavit,
        public readonly string $certifiedMeans,
        public readonly string $affidavitMeans,
        public readonly array $notes,
        public readonly array $declaration,
    ) {}

    /** @param  array<string, mixed>  $a */
    public static function fromArray(array $a): self
    {
        $problems = self::problems($a);
        if ($problems !== []) {
            throw new InvalidArgumentException('This translation rule cannot be used yet: '.implode(' ', $problems));
        }
        $lines = fn (string $k) => array_values(array_filter(array_map(fn ($v) => trim((string) $v), (array) ($a[$k] ?? [])), fn ($v) => $v !== ''));

        return new self(trim($a['authority']), trim($a['country']), trim($a['source_url']), $a['read_on'], $lines('languages'),
            array_values(array_map(fn ($b) => ['key' => (string) $b['key'], 'label' => trim((string) $b['label'])], $a['barred'])),
            array_intersect_key($a['affidavit'], array_flip(self::STANDINGS)), trim($a['certified_means']), trim($a['affidavit_means']),
            $lines('notes'), $lines('declaration'));
    }

    /**
     * Everything still missing, for the admin's screen. Empty: it can be used.
     *
     * @param  array<string, mixed>  $a
     * @return array<string, string> field => what to do
     */
    public static function problems(array $a): array
    {
        $out = [];
        $words = ['authority' => 'Say whose rule this is.', 'country' => 'Say which country it is about.',
            'certified_means' => 'Say what a certified translator is.', 'affidavit_means' => 'Say what an affidavit has to be.'];
        foreach ($words as $key => $say) {
            if (! is_string($a[$key] ?? null) || trim($a[$key]) === '') {
                $out[$key] = $say;
            }
        }
        if (! is_string($a['source_url'] ?? null) || ! preg_match('#^https://\S+$#', trim($a['source_url']))) {
            $out['source_url'] = 'Give the page the rule was read on, starting with https://.';
        }
        if (! is_string($a['read_on'] ?? null) || preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $a['read_on'], $d) !== 1 || ! checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
            $out['read_on'] = 'Say which day the page was read.';
        }
        $some = fn (string $k) => is_array($a[$k] ?? null) && array_filter($a[$k], fn ($v) => is_string($v) && trim($v) !== '') !== [];
        if (! $some('languages')) {
            $out['languages'] = 'Say which languages a document may be translated into.';
        }
        if (! $some('declaration')) {
            $out['declaration'] = 'Write what the translator declares.';
        }
        $barred = is_array($a['barred'] ?? null) ? $a['barred'] : [];
        if ($barred === [] || array_filter($barred, fn ($b) => ! is_array($b) || trim((string) ($b['key'] ?? '')) === '' || trim((string) ($b['label'] ?? '')) === '') !== []) {
            $out['barred'] = 'List who may not translate, each with its words.';
        }
        foreach (self::STANDINGS as $standing) {
            if (! in_array($a['affidavit'][$standing] ?? null, [self::REQUIRED, self::NOT_NEEDED, self::REFUSED], true)) {
                $out['affidavit'] = 'Say for each kind of translator whether an affidavit is needed.';
            }
        }

        return $out;
    }

    /** @return array<string, mixed> kept with the pack, so a later change to the rule never rewrites what was agreed */
    public function toArray(): array
    {
        return ['authority' => $this->authority, 'country' => $this->country, 'source_url' => $this->sourceUrl, 'read_on' => $this->readOn,
            'languages' => $this->languages, 'barred' => $this->barred, 'affidavit' => $this->affidavit, 'certified_means' => $this->certifiedMeans,
            'affidavit_means' => $this->affidavitMeans, 'notes' => $this->notes, 'declaration' => $this->declaration];
    }

    /** @return list<string> the kinds of translator this authority accepts */
    public function accepted(): array
    {
        return array_values(array_filter(self::STANDINGS, fn ($s) => $this->affidavit[$s] !== self::REFUSED));
    }

    public function needsAffidavit(string $standing): bool
    {
        return ($this->affidavit[$standing] ?? null) === self::REQUIRED;
    }
}
