<?php

namespace Shirahcan\AiClient\Laravel\BulkLetters;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\DocumentToolRun;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;
use Shirahcan\AiClient\Exceptions\AiUnavailableException;
use Shirahcan\AiClient\Laravel\Fillable\AnswerSheet;
use Shirahcan\AiClient\Laravel\Fillable\CannotDoThat;
use Shirahcan\AiClient\Laravel\Fillable\FillableFiles;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableVersion;
use Shirahcan\AiClient\ReadTable;

/**
 * One checked document filled in for many people and sent to each (1.132.0; Portify plan shared-document-tools-2, 12).
 *
 * WHO MAY CALL WHAT is the product's door. What this class holds: nothing goes out with a hole in it, each person's is
 * sent once however often Send is pressed, one that fails never stops the rest, and what has not gone can be stopped.
 *
 * AI only for a spreadsheet, once, to say which column is which blank (ai-service `documents/table`). Filling is code.
 */
final class BulkLetters
{
    public const MOST_PEOPLE = 200;

    /** What somebody agrees to when their saved signature goes on every copy; kept in each document's record. */
    public const SIGN_WORDS = 'Put my saved signature on each of these documents. I have looked at them, and I am signing every one.';

    /** Asked of a spreadsheet beside the blanks. */
    private const WANTED = ['The full name of the person on the row', 'The email address of the person on the row'];

    public function __construct(private readonly BulkLetterHost $host, private readonly AiClient $ai, private readonly FillableFiles $files) {}

    /** @return Builder<BulkLetter> what this person sees here: everything that was sent, and their own drafts */
    public function on(string $subjectRef, string $askedBy): Builder
    {
        return BulkLetter::query()->where('subject_ref', $subjectRef)
            ->where(fn ($q) => $q->where('status', '!=', BulkLetter::DRAFT)->orWhere('asked_by', $askedBy));
    }

    public function start(string $subjectRef, string $askedBy, string $templateId, string $title): BulkLetter
    {
        $version = $this->host->version($subjectRef, $askedBy, $templateId);
        foreach ($version->blanks as $blank) {
            if (in_array($blank['type'], ['file', 'photo'], true) && ($blank['role'] ?? null) === null) {
                throw new CannotDoThat('This document asks you to '.($blank['type'] === 'photo' ? 'add a picture' : 'attach a file')." (\"{$blank['label']}\"), so it can only be sent to one person at a time.");
            }
        }
        $letter = new BulkLetter(['subject_ref' => $subjectRef, 'asked_by' => $askedBy, 'title' => mb_substr(trim($title), 0, 200), 'status' => BulkLetter::DRAFT]);
        $letter->version()->associate($version);
        $theirs = $this->host->parts($version);
        $roles = [];
        foreach ($letter->parts() as $key) {
            $roles[$key] = ['is' => match ($key) {
                $theirs['me'] => 'me', $theirs['each'] => 'each', default => null
            }];
        }
        // One part and nobody named for it: it is the person's.
        if (count($roles) === 1 && reset($roles)['is'] === null) {
            $roles = [array_key_first($roles) => ['is' => 'each']];
        }
        $letter->setup = ['roles' => $roles];
        $letter->save();

        return $letter;
    }

    /** @param  list<string>  $refs  of {@see BulkLetterHost::people()} */
    public function choose(BulkLetter $letter, array $refs): void
    {
        $this->draft($letter, function (BulkLetter $letter) use ($refs) {
            $offered = array_column($this->host->people($letter->subject_ref), null, 'ref');
            $refs = array_values(array_unique(array_filter($refs, fn ($ref) => isset($offered[$ref]))));
            $this->few(count($refs));
            if ($letter->set('source') !== 'people') {
                $letter->people()->delete();
                $this->put($letter, ['source' => 'people', 'sheet' => null, 'name' => null, 'email' => null, 'dates' => null,
                    'from' => array_filter($letter->set('from', []) ?? [], fn ($from) => ! isset($from['columns']))]);
            }
            $letter->people()->whereNotIn('person_ref', $refs)->delete();
            // Positions are unique, so everybody steps aside before taking their own (and is read again after it).
            $letter->people()->update(['position' => DB::raw('position + 10000')]);
            $had = $letter->people()->get()->keyBy('person_ref');
            foreach ($refs as $i => $ref) {
                ($had[$ref] ?? $letter->people()->make(['person_ref' => $ref, 'status' => BulkLetterPerson::NEW]))->fill(['position' => $i + 1])->save();
            }
        });
    }

    /** Asks for the spreadsheet to be read; {@see takeSheet()} takes it in once it has been. */
    public function sheet(BulkLetter $letter, string $bytes, string $filename): void
    {
        $this->draft($letter, fn () => null);
        // Asked for before anything is locked: it is another service, and it takes its time.
        $blanks = $this->asked($letter);
        $names = array_column($letter->version->roles, 'name', 'key');
        $each = $letter->partOf('each');
        $wanted = [...self::WANTED, ...array_map(fn (array $b) => $b['label'].' ('.match ($b['type']) {
            'date' => 'a date', 'number' => 'a number', 'checkbox' => 'yes or no', 'choice' => 'one of: '.implode(' / ', $b['options'] ?? []), default => 'words',
        }.(($b['role'] ?? null) === null || $b['role'] === $each ? '' : ', about '.$names[$b['role']]).')', $blanks)];
        $run = $this->ai->documents()->table($bytes, $filename, array_map(fn ($w) => mb_substr($w, 0, 300), $wanted));

        $this->draft($letter, function (BulkLetter $letter) use ($run, $filename, $blanks) {
            $letter->people()->delete();
            $this->put($letter, ['source' => 'sheet', 'sheet' => ['run' => $run->id, 'file' => mb_substr($filename, 0, 200), 'status' => 'reading',
                'asked' => array_map(fn (array $b) => (string) $b['id'], $blanks)], 'from' => null, 'name' => null, 'email' => null, 'dates' => null]);
        });
    }

    /** Takes in what was read, once. Safe to call as often as a screen polls. */
    public function takeSheet(BulkLetter $letter): BulkLetter
    {
        if ($letter->status !== BulkLetter::DRAFT || ($letter->set('sheet', [])['status'] ?? null) !== 'reading') {
            return $letter;
        }
        $run = $letter->set('sheet')['run'];
        try {
            $read = $this->ai->documents()->tableStatus($run);
        } catch (AiUnavailableException $e) {
            if (! $e instanceof AiRequestRefusedException || $e->status !== 404) {
                return $letter; // a moment's trouble: the next look asks again
            }
            $read = new ReadTable($run, DocumentToolRun::FAILED, error: 'This spreadsheet is no longer here. Bring it again.'); // kept for a day
        }
        if (! $read->isReady() && ! $read->isFailed()) {
            return $letter;
        }

        return $this->draft($letter, function (BulkLetter $letter) use ($read, $run) {
            $sheet = $letter->set('sheet') ?? [];
            if (($sheet['run'] ?? null) !== $run || $sheet['status'] !== 'reading') {
                return; // another file was brought, or it was taken in a moment ago
            }
            if ($read->isFailed()) {
                $this->put($letter, ['sheet' => ['status' => 'failed', 'problem' => $read->error ?: 'This spreadsheet could not be read.'] + $sheet]);

                return;
            }
            $rows = array_slice($read->rows, 0, self::MOST_PEOPLE);
            foreach (array_values($rows) as $i => $cells) {
                $letter->people()->create(['position' => $i + 1, 'status' => BulkLetterPerson::NEW, 'cells' => $cells]);
            }
            $found = fn (int $n) => isset($read->matches[$n]) ? ['columns' => $read->matches[$n]['columns'], 'sure' => $read->matches[$n]['sure']] : null;
            $from = [];
            foreach ($sheet['asked'] as $i => $id) {
                if (($match = $found($i + count(self::WANTED))) !== null) {
                    $from[$id] = $match;
                }
            }
            $this->put($letter, ['sheet' => ['status' => 'ready', 'columns' => $read->columns, 'left_out' => $read->leftOut + count($read->rows) - count($rows)] + $sheet,
                'name' => $found(0), 'email' => $found(1), 'from' => $from]);
        });
    }

    /**
     * What the person changed, any part of it.
     *
     * @param  array{from?: array<string, ?array>, name?: ?array, email?: ?array, dates?: array<int, string>, roles?: array<string, array>, sign?: bool, message?: ?string, last_day?: ?string, title?: string, people?: array<string, array{included?: bool, typed?: array<string, mixed>}>}  $changes
     */
    public function keep(BulkLetter $letter, array $changes): void
    {
        $this->draft($letter, function (BulkLetter $letter) use ($changes) {
            $columns = count($letter->set('sheet', [])['columns'] ?? []);
            $picked = function (?array $from) use ($columns) {
                $cols = $from['columns'] ?? null;
                if ($cols === null || $cols === [] || array_filter($cols, fn ($c) => ! is_int($c) || $c < 0 || $c >= $columns) !== [] || count($cols) > 3) {
                    return null;
                }

                return ['columns' => array_values(array_unique($cols))];
            };
            $blanks = array_column($this->asked($letter), null, 'id');
            $setup = [];
            if (isset($changes['from'])) {
                $setup['from'] = $letter->set('from', []) ?? [];
                foreach (array_intersect_key($changes['from'], $blanks) as $id => $from) {
                    unset($setup['from'][$id]);
                    if (is_array($from) && array_key_exists('same', $from)) {
                        if (($fault = AnswerSheet::fault($blanks[$id], $from['same'])) !== null) {
                            throw new CannotDoThat($fault, [$id => $fault]);
                        }
                        $setup['from'][$id] = ['same' => $from['same']];
                    } elseif (is_array($from) && ($from['each'] ?? false)) {
                        $setup['from'][$id] = ['each' => true];
                    } elseif (($cols = $picked($from)) !== null) {
                        $setup['from'][$id] = $cols;
                    }
                }
            }
            foreach (['name', 'email'] as $key) {
                if (array_key_exists($key, $changes)) {
                    $setup[$key] = $picked($changes[$key]);
                }
            }
            if (isset($changes['dates'])) {
                $setup['dates'] = array_filter($changes['dates'], fn ($o, $n) => in_array($o, ['dmy', 'mdy'], true) && $n < $columns, ARRAY_FILTER_USE_BOTH) + ($letter->set('dates') ?? []);
            }
            if (isset($changes['roles'])) {
                $setup['roles'] = $this->roles($letter, $changes['roles']);
            }
            foreach (['sign' => 'boolval', 'message' => fn ($v) => trim((string) $v) ?: null, 'last_day' => fn ($v) => $v ?: null] as $key => $as) {
                if (array_key_exists($key, $changes)) {
                    $setup[$key] = $as($changes[$key]);
                }
            }
            if (trim((string) ($changes['title'] ?? '')) !== '') {
                $letter->title = mb_substr(trim($changes['title']), 0, 200);
            }
            $this->put($letter, $setup);

            foreach ($letter->people()->whereIn('id', array_keys($changes['people'] ?? []))->get() as $person) {
                $change = $changes['people'][$person->id];
                $typed = $person->typed ?? [];
                foreach ($change['typed'] ?? [] as $key => $value) {
                    if ($value === null) {
                        unset($typed[$key]); // back to where it came from; an empty text leaves it empty
                    } elseif (is_scalar($value) && (isset($blanks[$key]) || in_array($key, [BulkLetterPerson::NAME, BulkLetterPerson::EMAIL], true))) {
                        $typed[$key] = is_string($value) ? mb_substr(trim($value), 0, 10000) : $value;
                    }
                }
                $person->update(['typed' => $typed ?: null] + (isset($change['included']) ? ['included' => (bool) $change['included']] : []));
            }
        });
    }

    /** This person's copy as it would go, to look at. Nothing is kept. */
    public function look(BulkLetter $letter, BulkLetterPerson $person): string
    {
        $made = $person->ready ?? $this->filling($letter)->of($person);
        $answers = array_diff_key($made['answers'], $made['lacks'] ?? []);
        if ($letter->set('sign') && ($mark = $this->host->mark($letter->subject_ref, $letter->asked_by)) !== null) {
            $answers += array_fill_keys(self::places($letter), $mark);
        }
        $version = $letter->version;
        $pdf = $this->files->get($version->file_ref);
        if ($pdf === null || ! hash_equals($version->file_sha256, hash('sha256', $pdf))) {
            throw new RuntimeException("The stored pages of document version {$version->id} are missing or are not the ones that were checked.");
        }

        return $this->ai->documents()->fillPlaces($pdf, AnswerSheet::of($version->blanks, $answers)->items($this->files))->pdf;
    }

    /**
     * Everybody whose copy is complete is sent theirs. ⚠ The rest are left out BY NAME, never sent with a hole.
     *
     * @param  int  $people  how many the person was told it goes to; another number now means something changed under them
     * @param  array{ip?: string, agent?: string}  $from
     */
    public function send(BulkLetter $letter, int $people, array $from = []): BulkLetter
    {
        return $this->draft($letter, function (BulkLetter $letter) use ($people, $from) {
            $this->settled($letter);
            $filling = $this->filling($letter);
            $going = [];
            foreach ($letter->people()->get() as $person) {
                $made = $filling->of($person);
                if (! $person->included || $made['lacks'] !== []) {
                    $person->update(['status' => BulkLetterPerson::LEFT_OUT, 'ready' => ['name' => $made['name'], 'email' => $made['email'], 'answers' => []],
                        'problem' => $person->included ? mb_substr(implode(' ', $made['lacks']), 0, 500) : null]);

                    continue;
                }
                unset($made['lacks']);
                $person->update(['status' => BulkLetterPerson::WAITING, 'ready' => $made, 'email_key' => BulkLetterPerson::keyOf($made['email'])]);
                $going[] = $person;
            }
            if ($going === []) {
                throw new CannotDoThat('Nobody\'s copy is complete yet.');
            }
            if (count($going) !== $people) {
                throw new CannotDoThat('This changed since you looked: it would now go to '.count($going).', not '.$people.'. Look again, then send.');
            }
            $this->put($letter, ['signed_from' => array_filter($from)]);
            $letter->update(['status' => BulkLetter::SENDING, 'sent_at' => now()]);
            $this->queue($going);
        });
    }

    /** Stops what has not gone yet. What somebody already has stays with them. */
    public function cancel(BulkLetter $letter): void
    {
        DB::transaction(function () use ($letter) {
            $now = BulkLetter::query()->whereKey($letter->getKey())->lockForUpdate()->firstOrFail();
            if ($now->status !== BulkLetter::SENDING) {
                throw new CannotDoThat($now->status === BulkLetter::DRAFT ? 'This has not been sent.' : 'Everybody\'s has already gone.');
            }
            $now->people()->where('status', BulkLetterPerson::WAITING)->update(['status' => BulkLetterPerson::CANCELLED]);
            $now->update(['status' => BulkLetter::CANCELLED, 'ended_at' => now()]);
        });
    }

    /** Tries again for those whose copy failed. */
    public function again(BulkLetter $letter): void
    {
        DB::transaction(function () use ($letter) {
            $now = BulkLetter::query()->whereKey($letter->getKey())->lockForUpdate()->firstOrFail();
            $failed = $now->people()->where('status', BulkLetterPerson::FAILED)->get();
            if ($now->status !== BulkLetter::SENT || $failed->isEmpty() || $now->emptied_at !== null) {
                throw new CannotDoThat('There is nobody to try again for.');
            }
            $failed->each(fn (BulkLetterPerson $p) => $p->update(['status' => BulkLetterPerson::WAITING, 'problem' => null]));
            $now->update(['status' => BulkLetter::SENDING, 'ended_at' => null]);
            $this->queue($failed->all());
        });
    }

    public function drop(BulkLetter $letter): void
    {
        $this->draft($letter, fn (BulkLetter $letter) => $letter->delete());
    }

    public function filling(BulkLetter $letter): Filling
    {
        return new Filling($letter, $this->host, $letter->people()->get());
    }

    /** Whether the one asking can put their saved signature on every copy: it is theirs, and it is all their part asks. */
    public function maySign(BulkLetter $letter): bool
    {
        $mine = $letter->partOf('me');
        if ($mine === null || self::places($letter) === []) {
            return false;
        }
        foreach ($letter->version->blanks as $blank) {
            if (($blank['role'] ?? null) === $mine && in_array($blank['type'], ['initials', 'file', 'photo'], true) && ($blank['required'] ?? false)) {
                return false;
            }
        }

        return $this->host->mark($letter->subject_ref, $letter->asked_by) !== null;
    }

    /** @return list<string> where the one asking signs */
    public static function places(BulkLetter $letter): array
    {
        $mine = $letter->partOf('me');

        return $mine === null ? [] : array_values(array_map(fn ($b) => (string) $b['id'],
            array_filter($letter->version->blanks, fn (array $b) => ($b['role'] ?? null) === $mine && $b['type'] === 'signature' && ! isset($b['same_as']))));
    }

    /**
     * Drafts nobody came back to are deleted; what a finished one was made from is emptied, for the documents
     * themselves are kept with their requests. @return array{0: int, 1: int}
     */
    public function purge(int $days): array
    {
        $dropped = BulkLetter::query()->where('status', BulkLetter::DRAFT)->where('updated_at', '<', now()->subDays($days))->get()->each->delete()->count();
        $emptied = 0;
        foreach (BulkLetter::query()->whereNotNull('ended_at')->where('ended_at', '<', now()->subDays($days))->whereNull('emptied_at')->cursor() as $letter) {
            foreach ($letter->people()->get() as $person) {
                // Who it was for still shows; their row and answers do not stay here.
                $person->update(['cells' => null, 'typed' => null, 'ready' => array_diff_key($person->ready ?? [], ['answers' => 1]) + ['answers' => []]]);
            }
            $letter->update(['emptied_at' => now()]);
            $emptied++;
        }

        return [$dropped, $emptied];
    }

    /** @return list<array<string, mixed>> the blanks somebody is asked about here */
    public function asked(BulkLetter $letter): array
    {
        return array_slice(array_values(array_filter($letter->version->blanks, Filling::isWritten(...))), 0, 140);
    }

    /** @param  array<string, array{is: ?string, name?: ?string, email?: ?string}>  $given */
    private function roles(BulkLetter $letter, array $given): array
    {
        $roles = $letter->set('roles', []);
        foreach (array_intersect_key($given, array_flip($letter->parts())) as $key => $role) {
            $roles[$key] = match ($role['is'] ?? null) {
                'me' => ['is' => 'me'],
                'each' => ['is' => 'each'],
                'other' => ['is' => 'other', 'name' => mb_substr(trim((string) ($role['name'] ?? '')), 0, 120), 'email' => strtolower(trim((string) ($role['email'] ?? '')))],
                default => ['is' => null],
            };
        }

        return $roles;
    }

    /** Everything that is the same for everybody is said. */
    private function settled(BulkLetter $letter): void
    {
        $names = array_column($letter->version->roles, 'name', 'key');
        $taken = [];
        foreach ($letter->parts() as $key) {
            $role = $letter->set('roles', [])[$key] ?? ['is' => null];
            if ($role['is'] === null) {
                throw new CannotDoThat("Say who \"{$names[$key]}\" is.");
            }
            if ($role['is'] !== 'other' && isset($taken[$role['is']])) {
                throw new CannotDoThat($role['is'] === 'me' ? 'You can only sign in one place as yourself.' : 'Each person can only be one of the people in the document.');
            }
            if ($role['is'] === 'other' && (($role['name'] ?? '') === '' || ! filter_var($role['email'] ?? '', FILTER_VALIDATE_EMAIL))) {
                throw new CannotDoThat("Write the name and email address of \"{$names[$key]}\".");
            }
            $taken[$role['is']] = true;
        }
        if ($letter->set('sign') && ! $this->maySign($letter)) {
            throw new CannotDoThat('Your saved signature cannot go on this document. Choose to sign each one yourself.');
        }
        $day = $letter->set('last_day');
        if ($day !== null && $this->host->endOf($day) < now()) {
            throw new CannotDoThat('The last day to sign has already passed.');
        }
    }

    /** @param  list<BulkLetterPerson>  $people */
    private function queue(array $people): void
    {
        $each = max(1, (int) config('ai-client.bulk_letters.a_minute', 30));
        foreach (array_values($people) as $i => $person) {
            SendBulkLetterJob::dispatch((string) $person->getKey())->delay($i < $each ? null : now()->addMinutes(intdiv($i, $each)))->afterCommit();
        }
    }

    private function few(int $people): void
    {
        if ($people > self::MOST_PEOPLE) {
            throw new CannotDoThat('Up to '.self::MOST_PEOPLE.' people can be sent a letter at a time.');
        }
    }

    /** @param  array<string, mixed>  $changes  null takes a key away */
    private function put(BulkLetter $letter, array $changes): void
    {
        $letter->setup = array_filter($changes + ($letter->setup ?? []), fn ($v) => $v !== null);
        $letter->save();
    }

    /** @param  Closure(BulkLetter): mixed  $do */
    private function draft(BulkLetter $letter, Closure $do): BulkLetter
    {
        return DB::transaction(function () use ($letter, $do) {
            $now = BulkLetter::query()->whereKey($letter->getKey())->lockForUpdate()->firstOrFail();
            if ($now->status !== BulkLetter::DRAFT) {
                throw new CannotDoThat('This has already been sent.');
            }
            $do($now);

            return $now;
        });
    }
}
