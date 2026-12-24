<?php

namespace Shirahcan\AiClient;

/**
 * An upload read into fixed pages and named blanks (1.108.0; Portify plan fillable-documents-2026-12-24).
 *
 * ⚠ A SUGGESTION FOR A PERSON TO CHECK, never something to send as it is. Every position was MEASURED on the page
 * except the ones marked `place = check`, which only the AI saw. `named` says how much of it the AI could name:
 * `ai`, `partly`, or `measured` (no model answered; labels are the words printed nearest).
 *
 * A blank: id, page (from 0), rect [left, top, right, bottom] in points from the page's top left as a reader sees it,
 * type (text, long_text, date, number, checkbox, choice, initials, signature, file), label, role, required, group and
 * group_takes (`one` or `many`) for tick boxes that answer one question, fact (one of the keys you sent, or null).
 */
final class FillableDocument
{
    /**
     * @param  list<array{width: float, height: float, scanned: bool}>  $pages
     * @param  list<array{key: string, name: string}>  $roles
     * @param  list<array<string, mixed>>  $blanks
     * @param  list<array<string, mixed>>  $ignored  measured places the AI judged not to be blanks, so a person can bring one back
     */
    public function __construct(
        public readonly DocumentToolRun $run,
        public readonly string $named = '',
        public readonly array $pages = [],
        public readonly array $roles = [],
        public readonly array $blanks = [],
        public readonly array $ignored = [],
    ) {}

    public static function fromAnswer(array $a): self
    {
        $found = (array) ($a['fillable'] ?? []);
        $list = fn (string $k) => array_values(array_filter((array) ($found[$k] ?? []), 'is_array'));

        return new self(DocumentToolRun::fromAnswer($a), (string) ($a['metadata']['named'] ?? ''),
            $list('pages'), $list('roles'), $list('blanks'), $list('ignored'));
    }

    /** @return list<array<string, mixed>> blanks whose position is the AI's estimate: ask a person to place these */
    public function toPlace(): array
    {
        return array_values(array_filter($this->blanks, fn (array $b) => ($b['place'] ?? '') === 'check'));
    }
}
