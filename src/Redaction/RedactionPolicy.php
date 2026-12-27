<?php

namespace Shirahcan\AiClient\Redaction;

use InvalidArgumentException;

/**
 * WHAT happens to each kind of personal detail in a document.
 *
 * One authority, read by the transformer, the patchers and the cache key. A caller names a preset and may override
 * single rules; anything malformed is refused by name rather than guessed at, because a typo in a policy would
 * otherwise leave a detail in a document an employer reads.
 *
 * ⚠ Beyond the spec's types, `age`, `gender`, `marital_status`, `religion` and `nationality` exist because
 * MployNow's live CVs carry them in "Label: value" headers (verified 2026-07-23). They are prohibited grounds
 * under Canadian human-rights law, so `resume_standard` omits them.
 */
final class RedactionPolicy
{
    public const ENTITIES = [
        'full_name', 'first_name', 'last_name', 'person', 'email', 'phone_number', 'street_address', 'city',
        'state_or_region', 'postal_code', 'country', 'social_url', 'website_url', 'date_of_birth', 'age', 'gender',
        'marital_status', 'religion', 'nationality', 'government_id', 'passport_number', 'national_id_number',
        'tax_id', 'company_name', 'other',
    ];

    public const ACTIONS = ['keep', 'omit', 'initial_last_name', 'initials_only', 'replace', 'mask', 'hash_token'];

    public const HEADSHOT_ACTIONS = ['keep', 'omit', 'blur'];

    /** The options each action takes, and their type. Anything else on a rule is refused. */
    private const OPTIONS = [
        'keep' => [],
        'omit' => ['cleanSeparators' => 'bool', 'cleanLabelPrefix' => 'bool'],
        'initial_last_name' => ['includeDot' => 'bool', 'keepMiddleName' => 'bool', 'preserveHyphenInitials' => 'bool'],
        'initials_only' => ['includeDot' => 'bool'],
        'replace' => ['value' => 'string'],
        'mask' => ['visibleStart' => 'int', 'visibleEnd' => 'int'],
        'hash_token' => ['prefix' => 'string'],
    ];

    private const OMIT = ['action' => 'omit', 'cleanSeparators' => true, 'cleanLabelPrefix' => true];

    private const KEEP = ['action' => 'keep'];

    /** The types a person's name is detected as; `names` in a policy styles all of them at once. */
    public const NAME_TYPES = ['full_name', 'person', 'last_name'];

    /**
     * @param  array<string, array<string, mixed>>  $rules  one rule per entity type, every type present
     * @param  list<string>  $allowList
     * @param  list<string>  $denyList
     * @param  array<string, string>  $denyReplacements  lower-cased denied text => what the caller wants written instead
     */
    private function __construct(
        public readonly string $preset,
        public readonly array $rules,
        public readonly string $headshot,
        public readonly bool $scrubMetadata,
        public readonly bool $scrubHyperlinks,
        public readonly array $allowList,
        public readonly array $denyList,
        public readonly array $denyReplacements = [],
        /** How a scan comes back: "template" (our clean layouts) or "page" (drawn again as it looks, PageRedraw). */
        public readonly string $rewriteAs = 'template',
    ) {}

    /** The default for MployNow and Portify: `{ "preset": "resume_standard" }`. */
    public static function standard(): self
    {
        return self::fromArray(['preset' => 'resume_standard']);
    }

    /** @param  array<string, mixed>  $in  the caller's policy JSON, decoded */
    public static function fromArray(array $in): self
    {
        $preset = (string) ($in['preset'] ?? 'resume_standard');
        $base = match ($preset) {
            'resume_standard', 'custom' => self::resumeStandard(),
            'strict_blind' => self::strictBlind(),
            default => throw new InvalidArgumentException("Unknown preset \"{$preset}\". Use resume_standard, strict_blind or custom."),
        };

        $rules = $base['rules'];
        // Product-agnostic and flexible (owner 2026-12-20): `names` styles every person-name type at once, e.g.
        // {"names": {"includeDot": false}} for "Mary W"; a rule override may leave out `action` to keep the preset's.
        $overrides = (array) ($in['rules'] ?? []);
        if (isset($in['names'])) {
            if (! is_array($in['names'])) {
                throw new InvalidArgumentException('"names" must be an object of name-rule options.');
            }
            foreach (self::NAME_TYPES as $type) {
                $overrides[$type] = $in['names'] + (is_array($overrides[$type] ?? null) ? $overrides[$type] : []);
            }
        }
        foreach ($overrides as $type => $override) {
            $type = self::entity((string) $type);
            if (is_array($override) && ! isset($override['action'])) {
                $override['action'] = $rules[$type]['action'];
            }
            $rules[$type] = self::merge($rules[$type], self::rule($type, $override));
        }

        $headshot = (string) ($in['headshotAction'] ?? $base['headshot']);
        if (! in_array($headshot, self::HEADSHOT_ACTIONS, true)) {
            throw new InvalidArgumentException("headshotAction must be keep, omit or blur, not \"{$headshot}\".");
        }

        $rewriteAs = $in['rewriteAs'] ?? 'template';
        if (! in_array($rewriteAs, ['template', 'page'], true)) {
            throw new InvalidArgumentException('rewriteAs must be template or page.');
        }

        [$deny, $say] = self::denied($in['customDenyList'] ?? []);

        return new self(
            $preset,
            $rules,
            $headshot,
            self::bool($in, 'scrubMetadata', true),
            self::bool($in, 'scrubHyperlinks', true),
            self::strings($in, 'customAllowList'),
            $deny,
            $say,
            $rewriteAs,
        );
    }

    /**
     * What a span becomes under this policy, or null to leave it as written. A value the caller DENIED always goes,
     * even when the preset keeps its type (an employer) or another tier found it first: the merged span still names
     * "deny_list" among its tiers, and that is what is checked, never the first tier alone.
     *
     * @param  array<string, mixed>  $span  {type, text, tier, tiers?}
     */
    public function replacementFor(array $span, RedactionTransformer $transformer): ?string
    {
        $text = (string) $span['text'];
        if ($this->isDenied($text)) {
            return $this->denyReplacements[self::plain($text)] ?? '';
        }
        $rule = $this->ruleFor((string) $span['type']);
        if ($rule['action'] !== 'keep') {
            // A wider span that only CONTAINS a denied piece ("Mary Watson" around a denied "Watson") still follows
            // its own type: the name becomes "Mary W.", never nothing (found end to end 2026-12-20: "Contact.").
            return $transformer->transform((string) $span['type'], $text, $rule);
        }
        // A kept type (an employer) with a denied piece inside: only that piece is written over.
        return $this->denies($span) ? $this->overDenied($text) : null;
    }

    /** Each denied value inside $text written over with its replacement (or removed), longest first. */
    private function overDenied(string $text): string
    {
        $deny = $this->denyList;
        usort($deny, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach ($deny as $d) {
            $say = $this->denyReplacements[self::plain($d)] ?? '';
            $text = (string) preg_replace('/(?<![\w])'.RuleDetector::loose($d).'(?![\w])/iu', addcslashes($say, '\\$'), $text);
        }

        return trim((string) preg_replace('/\s{2,}/u', ' ', $text));
    }

    /** The action an audit records for a span: "deny" for the caller's own list, else the type's rule. */
    public function actionFor(array $span, string $replacement): string
    {
        if ($replacement === '') {
            return 'omit';
        }

        return $this->denies($span) ? 'deny' : (string) $this->ruleFor((string) $span['type'])['action'];
    }

    /** @param  array<string, mixed>  $span */
    private function denies(array $span): bool
    {
        return in_array('deny_list', (array) ($span['tiers'] ?? [$span['tier'] ?? null]), true) || $this->isDenied((string) $span['text']);
    }

    /**
     * customDenyList: plain strings are removed; `{"text": "Acme Ltd", "replacement": "a company"}` is written over
     * with the caller's own words (MployNow's Mira names what she hides).
     *
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private static function denied(mixed $list): array
    {
        if (! is_array($list)) {
            throw new InvalidArgumentException('customDenyList must be a list.');
        }
        $deny = [];
        $say = [];
        foreach ($list as $item) {
            if (is_array($item) && is_string($item['text'] ?? null) && (! isset($item['replacement']) || is_string($item['replacement']))) {
                $text = trim($item['text']);
                $replacement = trim((string) ($item['replacement'] ?? ''));
            } elseif (is_string($item)) {
                [$text, $replacement] = [trim($item), ''];
            } else {
                throw new InvalidArgumentException('customDenyList holds strings or {"text", "replacement"} objects.');
            }
            if ($text !== '') {
                $deny[] = $text;
                if ($replacement !== '') {
                    $say[self::plain($text)] = $replacement;
                }
            }
        }

        return [array_values(array_unique($deny)), $say];
    }

    /** @return array<string, mixed> the rule for a detected type; an unknown type is omitted, never kept */
    public function ruleFor(string $type): array
    {
        return $this->rules[$type] ?? $this->rules['other'];
    }

    /** Exact strings the caller says are never personal ("AWS", "React"), compared without case. */
    public function isAllowed(string $text): bool
    {
        return in_array(mb_strtolower(trim($text)), array_map(fn ($s) => mb_strtolower(trim($s)), $this->allowList), true);
    }

    /** Exact strings the caller says are always removed, whether or not anything detected them. */
    public function isDenied(string $text): bool
    {
        return in_array(self::plain($text), array_map(self::plain(...), $this->denyList), true);
    }

    /** One spelling whatever the case and spacing, so a name over two lines is still the denied one. */
    private static function plain(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /** Canonical form: same policy, same array, so it can key the cache. */
    public function toArray(): array
    {
        $rules = $this->rules;
        ksort($rules);
        foreach ($rules as &$rule) {
            ksort($rule);
        }
        $allow = $this->allowList;
        $deny = $this->denyList;
        sort($allow);
        sort($deny);
        // Read back by fromArray (the job rebuilds the policy from the stored row), so replacements stay objects.
        $deny = array_map(fn (string $d) => isset($this->denyReplacements[self::plain($d)])
            ? ['text' => $d, 'replacement' => $this->denyReplacements[self::plain($d)]] : $d, $deny);

        return ['preset' => $this->preset, 'rules' => $rules, 'headshotAction' => $this->headshot,
            'scrubMetadata' => $this->scrubMetadata, 'scrubHyperlinks' => $this->scrubHyperlinks,
            'customAllowList' => $allow, 'customDenyList' => $deny]
            // Only when asked for, so every policy stored or cached before it keeps its key.
            + ($this->rewriteAs === 'template' ? [] : ['rewriteAs' => $this->rewriteAs]);
    }

    /** @return array{rules: array<string, array<string, mixed>>, headshot: string} */
    private static function resumeStandard(): array
    {
        // "Mary Jane Watson" -> "Mary W." (owner 2026-12-20: the full stop is the default; any caller can change it).
        $name = ['action' => 'initial_last_name', 'includeDot' => true, 'keepMiddleName' => false, 'preserveHyphenInitials' => false];
        $rules = array_fill_keys(self::ENTITIES, self::OMIT);
        foreach (self::NAME_TYPES as $type) {
            $rules[$type] = $name;
        }
        // A first name alone is what "John D" keeps; the employer and the place are what a resume is about.
        foreach (['first_name', 'city', 'state_or_region', 'country', 'company_name'] as $type) {
            $rules[$type] = self::KEEP;
        }

        return ['rules' => $rules, 'headshot' => 'omit'];
    }

    /** @return array{rules: array<string, array<string, mixed>>, headshot: string} */
    private static function strictBlind(): array
    {
        $rules = array_fill_keys(self::ENTITIES, self::OMIT);
        $rules['full_name'] = $rules['person'] = ['action' => 'replace', 'value' => '[Candidate]'];
        $rules['company_name'] = self::KEEP;

        return ['rules' => $rules, 'headshot' => 'omit'];
    }

    private static function entity(string $type): string
    {
        if (! in_array($type, self::ENTITIES, true)) {
            throw new InvalidArgumentException("Unknown entity type \"{$type}\" in rules.");
        }

        return $type;
    }

    /** @return array<string, mixed> */
    private static function rule(string $type, mixed $rule): array
    {
        $action = is_array($rule) ? ($rule['action'] ?? null) : null;
        if (! is_string($action) || ! in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException("The rule for \"{$type}\" needs an action: ".implode(', ', self::ACTIONS).'.');
        }
        foreach ($rule as $key => $value) {
            if ($key === 'action') {
                continue;
            }
            $want = self::OPTIONS[$action][$key] ?? null;
            if ($want === null) {
                throw new InvalidArgumentException("\"{$key}\" is not an option of {$action} (rule for \"{$type}\").");
            }
            $ok = match ($want) {
                'bool' => is_bool($value),
                'int' => is_int($value) && $value >= 0,
                'string' => is_string($value),
            };
            if (! $ok) {
                throw new InvalidArgumentException("\"{$key}\" on the rule for \"{$type}\" must be a {$want}.");
            }
        }
        if ($action === 'replace' && ! isset($rule['value'])) {
            throw new InvalidArgumentException("The replace rule for \"{$type}\" needs a value.");
        }

        return $rule;
    }

    /** Same action: the override's options win over the preset's. Another action: the override replaces it. */
    private static function merge(array $base, array $override): array
    {
        return ($base['action'] ?? null) === $override['action'] ? array_merge($base, $override) : $override;
    }

    private static function bool(array $in, string $key, bool $default): bool
    {
        if (! array_key_exists($key, $in)) {
            return $default;
        }
        if (! is_bool($in[$key])) {
            throw new InvalidArgumentException("{$key} must be true or false.");
        }

        return $in[$key];
    }

    /** @return list<string> */
    private static function strings(array $in, string $key): array
    {
        $list = $in[$key] ?? [];
        if (! is_array($list) || array_filter($list, fn ($s) => ! is_string($s)) !== []) {
            throw new InvalidArgumentException("{$key} must be a list of strings.");
        }

        return array_values(array_filter(array_map('trim', $list), fn ($s) => $s !== ''));
    }
}
