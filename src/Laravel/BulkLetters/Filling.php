<?php

namespace Shirahcan\AiClient\Laravel\BulkLetters;

use Illuminate\Support\Collection;
use Shirahcan\AiClient\Laravel\Fillable\AnswerSheet;
use Shirahcan\AiClient\Laravel\Fillable\Layout;

/**
 * One letter's answers for each person: what each blank says, and what is still missing (1.132.0). Reads only.
 *
 * Where an answer comes from, first to last: what was written for this person by hand; what the sender chose for the
 * blank (columns of the spreadsheet, the same for everybody, or by hand for each); what the product knows about the
 * person; what it knows for everybody.
 */
final class Filling
{
    /** @var list<array<string, mixed>> */
    private array $blanks;

    /** @var array<string, mixed> */
    private array $everybody;

    /** @var array<string, array{name: string, email: ?string, about?: ?string}> */
    private array $offered = [];

    /** @var array<int, ?string> column => dmy, mdy, ask */
    private array $orders = [];

    /** @param  Collection<int, BulkLetterPerson>  $people  everybody on the letter: a column's dates are read together */
    public function __construct(private readonly BulkLetter $letter, private readonly BulkLetterHost $host, Collection $people)
    {
        $this->blanks = array_values(array_filter($letter->version->blanks, self::isWritten(...)));
        $this->everybody = $host->answers($letter->subject_ref, $letter->asked_by, $this->blanks, null);
        if ($letter->set('source') === 'people') {
            $this->offered = array_column($host->people($letter->subject_ref), null, 'ref');
        }
        foreach (array_keys((array) ($letter->set('sheet', [])['columns'] ?? [])) as $n) {
            $found = Cell::order($people->map(fn (BulkLetterPerson $p) => (string) ($p->cells[$n] ?? ''))->all());
            $this->orders[$n] = $found === 'ask' ? ($letter->set('dates', [])[$n] ?? 'ask') : $found;
        }
    }

    /** Written by the sender or known before: not a mark, not a file or a picture, not a repeat of another. */
    public static function isWritten(array $blank): bool
    {
        return ! in_array($blank['type'], [...Layout::PERSONAL, 'file', 'photo'], true) && ! isset($blank['same_as']);
    }

    /** @return list<array<string, mixed>> */
    public function blanks(): array
    {
        return $this->blanks;
    }

    /** What the product fills in for everybody, unless the sender chose otherwise. */
    public function known(string $blankId): mixed
    {
        return $this->everybody[$blankId] ?? null;
    }

    /** Whether somebody has to say which number is the month in this column. */
    public function mustAskOrder(int $column): bool
    {
        return ($this->orders[$column] ?? null) === 'ask';
    }

    /** @return ?array{name: string, email: ?string, about?: ?string} */
    public function offeredPerson(string $ref): ?array
    {
        return $this->offered[$ref] ?? null;
    }

    /** @return array{name: string, email: string, answers: array<string, mixed>, lacks: array<string, string>} lacks: blank id, @name or @email => what to do */
    public function of(BulkLetterPerson $person): array
    {
        $typed = $person->typed ?? [];
        $them = $person->person_ref !== null ? ($this->offered[$person->person_ref] ?? null) : null;
        $said = fn (string $key, string $setup, ?string $known) => trim((string) ($typed[$key] ?? $known ?? $this->cells($person, $this->letter->set($setup, [])['columns'] ?? [])));
        $name = $said(BulkLetterPerson::NAME, 'name', $them['name'] ?? null);
        $email = strtolower($said(BulkLetterPerson::EMAIL, 'email', $them['email'] ?? null));

        $lacks = [];
        if ($name === '') {
            $lacks[BulkLetterPerson::NAME] = 'Write their name.';
        } elseif (mb_strlen($name) > 120) {
            $lacks[BulkLetterPerson::NAME] = 'Their name takes up to 120 characters.';
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $lacks[BulkLetterPerson::EMAIL] = $email === '' ? 'Write their email address.' : 'That is not an email address.';
        }

        $own = $person->person_ref !== null ? $this->host->answers($this->letter->subject_ref, $this->letter->asked_by, $this->blanks, $person->person_ref) : [];
        $answers = [];
        foreach ($this->blanks as $blank) {
            $id = (string) $blank['id'];
            $value = array_key_exists($id, $typed) ? $typed[$id] : $this->chosen($blank, $person, $own);
            if ($value === null || $value === '') {
                continue;
            }
            $answers[$id] = $value;
            if (($fault = AnswerSheet::fault($blank, $value)) !== null) {
                $lacks[$id] = $fault;
            }
        }
        $sheet = AnswerSheet::of($this->letter->version->blanks, array_diff_key($answers, $lacks));
        $mine = $this->letter->set('sign') ? $this->letter->partOf('me') : null;
        foreach ($sheet->missing(null) + ($mine === null ? [] : $sheet->missing($mine)) as $id => $what) {
            // The saved signature goes on when it is sent; anything else in that part has to be there first.
            if (! in_array($sheet->blank((string) $id)['type'], Layout::PERSONAL, true)) {
                $lacks[$id] ??= $what;
            }
        }

        return compact('name', 'email', 'answers', 'lacks');
    }

    private function chosen(array $blank, BulkLetterPerson $person, array $own): mixed
    {
        $id = (string) $blank['id'];
        $from = $this->letter->set('from', [])[$id] ?? null;
        if (isset($from['columns'])) {
            $order = count($from['columns']) === 1 ? ($this->orders[$from['columns'][0]] ?? null) : null;

            return Cell::as($blank, $this->cells($person, $from['columns']), $order);
        }
        if (array_key_exists('same', $from ?? [])) {
            return $from['same'];
        }

        return isset($from['each']) ? null : ($own[$id] ?? $this->everybody[$id] ?? null);
    }

    /** @param  list<int>  $columns */
    private function cells(BulkLetterPerson $person, array $columns): string
    {
        return implode(' ', array_filter(array_map(fn (int $n) => trim((string) ($person->cells[$n] ?? '')), $columns), fn ($c) => $c !== ''));
    }
}
