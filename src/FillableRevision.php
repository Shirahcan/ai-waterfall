<?php

namespace Shirahcan\AiClient;

/**
 * A second look at a fillable document (1.109.0; Portify plan fillable-documents-2026-12-24, 06m).
 *
 * ⚠ SUGGESTIONS. A person says yes or no to each; ai-ui's `useLayoutEditor().accept()` applies the ones they take.
 *
 * A change is {do: add, blank}, {do: change, id, with} or {do: remove, id}, each with `why`. An added blank whose
 * `place` is `check` was only seen by the AI, so a person confirms where it is. `roles` are new people the changes
 * need. `notes` say what could not be done. `looked` is `ai`, or `partly` when some pages could not be read: say so.
 */
final class FillableRevision
{
    /**
     * @param  list<array<string, mixed>>  $changes
     * @param  list<array{key: string, name: string}>  $roles
     * @param  list<string>  $notes
     */
    public function __construct(
        public readonly DocumentToolRun $run,
        public readonly string $looked = '',
        public readonly array $changes = [],
        public readonly array $roles = [],
        public readonly array $notes = [],
    ) {}

    public static function fromAnswer(array $a): self
    {
        $said = (array) ($a['proposal'] ?? []);

        return new self(DocumentToolRun::fromAnswer($a), (string) ($a['metadata']['looked'] ?? ''),
            array_values(array_filter((array) ($said['changes'] ?? []), 'is_array')),
            array_values(array_filter((array) ($said['roles'] ?? []), 'is_array')),
            array_values(array_filter((array) ($said['notes'] ?? []), 'is_string')));
    }
}
