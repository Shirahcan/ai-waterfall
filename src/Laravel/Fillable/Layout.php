<?php

namespace Shirahcan\AiClient\Laravel\Fillable;

/**
 * The pages, roles and blanks a person checked, made safe to freeze (1.108.0, fillable-documents 04a).
 *
 * A blank: {id, page, rect, type, label, role?, required?, group?, group_takes?, options?, fact?, source?, show_when?}.
 * `role` null is a blank the SENDER fills in before sending. `show_when` is {blank, is}: asked only after that answer.
 * `same_as` is the id of the blank this one repeats (1.110.0): a name printed ten times is asked once and set ten times.
 * `photo` (1.153.0) prints a picture in its place, another on each copy; `fit` is `whole` (all of it) or `fill` (the box).
 *
 * ⚠ EVERY PROBLEM AT ONCE, NAMED BY LABEL. A person fixing a layout must not find its faults one save at a time.
 */
final class Layout
{
    public const TYPES = ['text', 'long_text', 'date', 'number', 'checkbox', 'choice', 'initials', 'signature', 'file', 'photo'];

    /** Nobody but the person themself may give these: never a fact, the sender or an assistant's suggestion. */
    public const PERSONAL = ['signature', 'initials'];

    private const KEEP = ['id', 'page', 'rect', 'type', 'label', 'role', 'required', 'group', 'group_label', 'group_takes', 'options', 'fact', 'source', 'show_when', 'same_as', 'fit'];

    /**
     * @param  list<array{width: float, height: float}>  $pages
     * @param  list<array{key: string, name: string}>  $roles
     * @param  list<array<string, mixed>>  $blanks
     * @return array{pages: list<array>, roles: list<array{key: string, name: string}>, blanks: list<array<string, mixed>>}
     *
     * @throws LayoutProblem
     */
    public static function checked(array $pages, array $roles, array $blanks): array
    {
        $problems = [];
        $people = [];
        foreach ($roles as $role) {
            $key = $role['key'] ?? null;
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,59}$/', $key) !== 1 || trim((string) ($role['name'] ?? '')) === '') {
                $problems[] = 'Each person needs a name.';
            } elseif (isset($people[$key])) {
                $problems[] = "\"{$role['name']}\" is listed twice.";
            } else {
                $people[$key] = ['key' => $key, 'name' => trim((string) $role['name'])];
            }
        }
        $byId = [];
        foreach ($blanks as $blank) {
            $id = (string) ($blank['id'] ?? '');
            $called = trim((string) ($blank['label'] ?? ''));
            $name = $called === '' ? "Blank {$id}" : "\"{$called}\"";
            if ($id === '' || mb_strlen($id) > 60 || isset($byId[$id])) {
                $problems[] = "{$name} needs an id of its own.";

                continue;
            }
            $byId[$id] = $blank;
            array_push($problems, ...array_map(fn ($p) => "{$name} {$p}", self::faults($blank, $called, $pages, $people)));
        }
        foreach ($byId as $id => $blank) {
            if (($blank['same_as'] ?? null) === null) {
                continue;
            }
            $first = self::first((string) $id, $byId);
            if ($first === null || ! self::repeats($blank, $byId[$first])) {
                $problems[] = '"'.($blank['label'] ?? $id).'" cannot repeat that answer.';
            } else {
                // Whoever answers the first one answers this, and it is there whenever the first one is.
                $byId[$id] = ['same_as' => $first] + array_intersect_key($byId[$first], array_flip(['role', 'required']))
                    + array_diff_key($blank, array_flip(['role', 'required', 'show_when']));
            }
        }
        foreach ($byId as $id => $blank) {
            // Depending on a repeat is depending on the first one, so a circle through a repeat is seen too.
            if (($first = $byId[(string) ($blank['show_when']['blank'] ?? '')]['same_as'] ?? null) !== null) {
                $byId[$id]['show_when']['blank'] = $first;
            }
        }
        foreach ($byId as $id => $blank) {
            if (($blank['show_when'] ?? null) !== null && ($p = self::conditionFault($id, $byId)) !== null) {
                $problems[] = '"'.($blank['label'] ?? $id).'" '.$p;
            }
        }
        if ($byId === []) {
            $problems[] = 'There is nothing to fill in or sign yet.';
        }
        if ($problems !== []) {
            throw new LayoutProblem(array_values(array_unique($problems)));
        }

        return ['pages' => array_values($pages), 'roles' => array_values($people),
            'blanks' => array_values(array_map(fn ($b) => array_filter(array_intersect_key($b, array_flip(self::KEEP)), fn ($v) => $v !== null), $byId))];
    }

    /** The blank at the start of a chain of repeats, or null when there is none (or it goes round in a circle). */
    private static function first(string $id, array $byId): ?string
    {
        for ($at = $id, $seen = []; ($next = $byId[$at]['same_as'] ?? null) !== null; $at = $next) {
            if (! is_string($next) || ! isset($byId[$next]) || isset($seen[$at])) {
                return null;
            }
            $seen[$at] = true;
        }

        return $at;
    }

    /** Writing repeats; a signature, a tick or a file is given each time on purpose. */
    private static function repeats(array $blank, array $first): bool
    {
        $kind = fn (array $b) => ($b['type'] ?? null) === 'long_text' ? 'text' : ($b['type'] ?? null);

        return in_array($kind($first), ['text', 'date', 'number', 'choice'], true) && $kind($blank) === $kind($first);
    }

    /** @return list<string> */
    private static function faults(array $blank, string $called, array $pages, array $people): array
    {
        $faults = [];
        $page = $blank['page'] ?? null;
        $rect = $blank['rect'] ?? null;
        $type = $blank['type'] ?? null;
        if ($called === '') {
            $faults[] = 'needs a label.';
        }
        if (! in_array($type, self::TYPES, true)) {
            $faults[] = 'needs a kind of answer.';
        }
        if (! is_int($page) || ! isset($pages[$page])) {
            $faults[] = 'is not on a page of this document.';
        } elseif (! self::onPage($rect, $pages[$page])) {
            $faults[] = 'is outside its page.';
        }
        $role = $blank['role'] ?? null;
        if ($role !== null && ! isset($people[$role])) {
            $faults[] = 'belongs to somebody who is not on the list.';
        }
        if ($role === null && in_array($type, self::PERSONAL, true)) {
            $faults[] = 'needs a person to sign it.';
        }
        if ($type === 'photo' && ! in_array($blank['fit'] ?? 'whole', ['whole', 'fill'], true)) {
            $faults[] = 'is shown whole, or fills its box.';
        }
        if ($type === 'choice' && array_filter((array) ($blank['options'] ?? []), fn ($o) => is_string($o) && trim($o) !== '') === []) {
            $faults[] = 'needs answers to choose from.';
        }

        return $faults;
    }

    public static function onPage(mixed $rect, array $page): bool
    {
        if (! is_array($rect) || count($rect) !== 4 || array_filter($rect, fn ($v) => ! is_int($v) && ! is_float($v)) !== []) {
            return false;
        }
        [$left, $top, $right, $bottom] = array_values($rect);

        return $left >= -1 && $top >= -1 && $right > $left && $bottom > $top
            && $right <= $page['width'] + 1 && $bottom <= $page['height'] + 1;
    }

    private static function conditionFault(string $id, array $byId): ?string
    {
        $seen = [];
        for ($at = $id; ($when = $byId[$at]['show_when'] ?? null) !== null; $at = $when['blank']) {
            if (! is_array($when) || ! is_string($when['blank'] ?? null) || ! array_key_exists('is', $when) || ! isset($byId[$when['blank']])) {
                return $at === $id ? 'depends on an answer that is not in this document.' : null;
            }
            if (isset($seen[$at])) {
                return 'depends on itself, in a circle.';
            }
            $seen[$at] = true;
        }

        return null;
    }
}
