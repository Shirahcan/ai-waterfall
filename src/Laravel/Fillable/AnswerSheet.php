<?php

namespace Shirahcan\AiClient\Laravel\Fillable;

use Illuminate\Support\Collection;
use RuntimeException;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableAnswer;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableRequest;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableVersion;

/**
 * One request's answers against its layout: what is asked, what is still missing, what gets printed (fillable 04b).
 * Reads only. The same rules serve the sender's part (role null) and each person's.
 */
final class AnswerSheet
{
    /** @var array<string, array<string, mixed>> */
    private array $blanks;

    /** @var array<string, FillableAnswer> */
    private array $answers;

    /** @param  ?Collection<int, FillableAnswer>  $answers  read from the request when not given */
    public function __construct(FillableRequest $request, ?Collection $answers = null)
    {
        $this->blanks = $request->version->blanksById();
        $this->answers = ($answers ?? $request->answers()->get())->keyBy('blank_id')->all();
    }

    /**
     * The same rules for answers that belong to no request yet: a page to look at before anything is sent (1.132.0).
     *
     * @param  list<array<string, mixed>>  $blanks
     * @param  array<string, mixed>  $answers  by blank id
     */
    public static function of(array $blanks, array $answers): self
    {
        $request = (new FillableRequest)->setRelation('version', new FillableVersion(['blanks' => $blanks]));

        return new self($request, new Collection(array_map(
            fn (string $id, mixed $value) => new FillableAnswer(['blank_id' => $id, 'value' => $value, 'source' => FillableAnswer::PERSON]),
            array_map(strval(...), array_keys($answers)), array_values($answers),
        )));
    }

    /** @return array<string, mixed>|null */
    public function blank(string $id): ?array
    {
        return $this->blanks[$id] ?? null;
    }

    /** A suggestion nobody confirmed is not an answer. */
    public function value(string $id): mixed
    {
        $id = $this->first($id);
        $answer = $this->answers[$id] ?? null;

        return $answer === null || $answer->source === FillableAnswer::SUGGESTED ? null : $answer->value;
    }

    /** The blank whose answer this one shows: itself, unless it repeats another. */
    public function first(string $id): string
    {
        return $this->blanks[$id]['same_as'] ?? $id;
    }

    /** Whether the blank is asked at all, given the answers so far. A blank under a hidden one is hidden too. */
    public function asked(string $id): bool
    {
        $when = $this->blanks[$this->first($id)]['show_when'] ?? null;

        return $when === null || ($this->asked($when['blank']) && ($this->value($when['blank']) ?? false) === $when['is']);
    }

    /**
     * Everything this role still has to do, in words. Empty means they may finish.
     *
     * @return array<string, string> blank id => what is wrong
     */
    public function missing(?string $role): array
    {
        $missing = $groups = [];
        foreach ($this->blanks as $id => $blank) {
            if (($blank['role'] ?? null) !== $role || isset($blank['same_as']) || ! $this->asked($id)) {
                continue;
            }
            $value = $this->value($id);
            if (($this->answers[$id] ?? null)?->source === FillableAnswer::SUGGESTED) {
                $missing[$id] = "Check the suggestion for \"{$blank['label']}\".";
            } elseif ($blank['type'] === 'checkbox' && isset($blank['group'])) {
                $group = &$groups[$blank['group']];
                $group ??= ['first' => $id, 'ticked' => 0, 'required' => false, 'one' => ($blank['group_takes'] ?? 'many') === 'one',
                    'asks' => ($blank['group_label'] ?? '') ?: $blank['group']];
                $group['ticked'] += $value === true ? 1 : 0;
                $group['required'] = $group['required'] || ($blank['required'] ?? false);
                unset($group);
            } elseif (($blank['required'] ?? false) && ($value === null || $value === '' || $value === false)) {
                $missing[$id] = match ($blank['type']) {
                    'checkbox' => 'Tick',
                    'photo' => 'Add',
                    default => 'Fill in',
                }." \"{$blank['label']}\".";
            }
        }
        foreach ($groups as $group) {
            if ($group['required'] && $group['ticked'] === 0) {
                $missing[$group['first']] = "Choose an answer for \"{$group['asks']}\".";
            } elseif ($group['one'] && $group['ticked'] > 1) {
                $missing[$group['first']] = "Choose only one answer for \"{$group['asks']}\".";
            }
        }

        return $missing;
    }

    /** @return list<string> the other tick boxes a tick here must clear */
    public function rivals(string $id): array
    {
        $blank = $this->blanks[$id];
        if ($blank['type'] !== 'checkbox' || ! isset($blank['group']) || ($blank['group_takes'] ?? 'many') !== 'one') {
            return [];
        }

        return array_values(array_filter(array_keys($this->blanks), fn ($other) => $other !== $id
            && ($this->blanks[$other]['group'] ?? null) === $blank['group'] && ($this->blanks[$other]['role'] ?? null) === ($blank['role'] ?? null)));
    }

    /** What is wrong with a value for this blank, or null. Empty is always allowed here: missing() says when it is not. */
    public static function fault(array $blank, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $label = "\"{$blank['label']}\"";

        return match ($blank['type']) {
            'text' => is_string($value) && mb_strlen($value) <= 500 ? null : "{$label} takes up to 500 characters.",
            'long_text' => is_string($value) && mb_strlen($value) <= 10000 ? null : "{$label} takes up to 10,000 characters.",
            'date' => is_string($value) && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $value, $d) === 1 && checkdate((int) $d[2], (int) $d[3], (int) $d[1])
                ? null : "{$label} takes a date.",
            'number' => is_string($value) && is_numeric($value) && strlen($value) <= 30 ? null : "{$label} takes a number.",
            'checkbox' => is_bool($value) ? null : "{$label} is ticked or not.",
            'choice' => in_array($value, $blank['options'] ?? [], true) ? null : "{$label} takes one of its own answers.",
            'signature', 'initials' => self::isMark($value) ? null : "{$label} takes a drawn or typed signature.",
            'file' => is_array($value) && is_string($value['ref'] ?? null) && is_string($value['name'] ?? null) ? null : "{$label} takes a file.",
            'photo' => self::isPhoto($value) ? null : "{$label} takes a picture.",
            default => "{$label} cannot be answered.",
        };
    }

    /** {ref, name, sha256, crop?}: a picture in your own storage, and the part of it to print as shares of its sides. */
    private static function isPhoto(mixed $value): bool
    {
        if (! is_array($value) || ! is_string($value['ref'] ?? null) || ! is_string($value['name'] ?? null) || preg_match('/^[0-9a-f]{64}$/', (string) ($value['sha256'] ?? '')) !== 1) {
            return false;
        }
        $crop = $value['crop'] ?? null;
        if ($crop === null) {
            return true;
        }

        return is_array($crop) && array_is_list($crop) && count($crop) === 4 && array_filter($crop, fn ($v) => (! is_int($v) && ! is_float($v)) || $v < 0 || $v > 1) === []
            && $crop[2] - $crop[0] >= 0.02 && $crop[3] - $crop[1] >= 0.02;
    }

    private static function isMark(mixed $value): bool
    {
        if (! is_array($value) || count($value) !== 1) {
            return false;
        }
        if (isset($value['typed'])) {
            return is_string($value['typed']) && trim($value['typed']) !== '' && mb_strlen($value['typed']) <= 120;
        }
        $image = $value['image'] ?? null;
        $bytes = is_string($image) && strlen($image) <= 1_000_000 ? base64_decode($image, true) : false;

        return $bytes !== false && (str_starts_with($bytes, "\x89PNG") || str_starts_with($bytes, "\xFF\xD8\xFF"));
    }

    /**
     * @param  ?FillableFiles  $files  where the photos are kept; needed when the document has a `photo` place
     * @return list<array<string, mixed>> for AiDocuments::fillPlaces: only what was asked and answered
     */
    public function items(?FillableFiles $files = null): array
    {
        $items = [];
        foreach ($this->blanks as $id => $blank) {
            $value = $this->asked($id) ? $this->value($id) : null;
            if ($value === null || $value === '' || $value === false) {
                continue;
            }
            $items[] = array_intersect_key($blank, array_flip(['id', 'page', 'rect', 'type', 'source', 'fit']))
                + ['value' => match ($blank['type']) {
                    'file' => $value['name'],
                    'photo' => self::photo($blank, $value, $files),
                    default => $value,
                }];
        }

        return $items;
    }

    /** ⚠ Never left out quietly: a document with a photo missing must not come out looking finished. */
    private static function photo(array $blank, array $value, ?FillableFiles $files): array
    {
        $bytes = $files?->get($value['ref']);
        if ($bytes === null || ! hash_equals($value['sha256'], hash('sha256', $bytes))) {
            throw new RuntimeException("The picture for \"{$blank['label']}\" is missing or is not the one that was given.");
        }

        return ['image' => base64_encode($bytes)] + (isset($value['crop']) ? ['crop' => $value['crop']] : []);
    }

    /** @return array<string, mixed> label => answer as data, signatures left out */
    public function data(): array
    {
        $data = [];
        foreach ($this->blanks as $id => $blank) {
            if (! isset($blank['same_as']) && $this->asked($id) && ! in_array($blank['type'], Layout::PERSONAL, true)) {
                $data[$id] = ['label' => $blank['label'], 'fact' => $blank['fact'] ?? null, 'value' => $this->value($id)];
            }
        }

        return $data;
    }
}
