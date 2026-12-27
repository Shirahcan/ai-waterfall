<?php

namespace Shirahcan\AiClient;

/** What a resume gives away about who wrote it and where they worked, and the skills it shows (1.145.0). */
final class PrivateDetails
{
    public const KINDS = ['organisation', 'address', 'personal', 'person'];

    /**
     * @param  list<array{text: string, kind: string, say: ?string}>  $hide  copied as written; `say` is what to write over an organisation
     * @param  list<string>  $skills
     */
    public function __construct(public readonly array $hide = [], public readonly array $skills = []) {}

    /** @param  array<string, mixed>  $a */
    public static function fromAnswer(array $a): self
    {
        $hide = [];
        foreach ((array) ($a['hide'] ?? []) as $h) {
            $text = is_array($h) && is_string($h['text'] ?? null) ? trim($h['text']) : '';
            // Longer than this is a sentence: hiding it would take the person's work out with the name.
            if ($text === '' || mb_strlen($text) > 160 || str_contains($text, AiDocuments::HIDDEN)) {
                continue;
            }
            $kind = in_array($h['kind'] ?? null, self::KINDS, true) ? $h['kind'] : 'organisation';
            $say = $kind === 'organisation' && is_string($h['say'] ?? null) ? trim($h['say']) : '';
            $hide[mb_strtolower($text)] ??= ['text' => $text, 'kind' => $kind, 'say' => $say !== '' && mb_strlen($say) <= 60 ? $say : null];
        }
        $skills = [];
        foreach ((array) ($a['skills'] ?? []) as $skill) {
            $skill = is_string($skill) ? trim($skill) : '';
            if ($skill !== '' && mb_strlen($skill) <= 60 && ! str_contains($skill, AiDocuments::HIDDEN)) {
                $skills[mb_strtolower($skill)] ??= $skill;
            }
        }

        return new self(array_values($hide), array_values($skills));
    }

    /** Both readings together; the first one's words win. */
    public function with(self $more): self
    {
        return self::fromAnswer(['hide' => [...$this->hide, ...$more->hide], 'skills' => [...$this->skills, ...$more->skills]]);
    }

    /** As a `customDenyList` for {@see Redaction\TextAnonymizer} and {@see AiAnonymizer::submit()}. */
    public function denyList(): array
    {
        return array_map(fn (array $h) => $h['say'] === null ? $h['text'] : ['text' => $h['text'], 'replacement' => $h['say']], $this->hide);
    }
}
