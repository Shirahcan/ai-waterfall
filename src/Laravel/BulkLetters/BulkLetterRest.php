<?php

namespace Shirahcan\AiClient\Laravel\BulkLetters;

use Illuminate\Support\Facades\DB;
use Shirahcan\AiClient\Laravel\Fillable\CannotDoThat;

/**
 * Whoever a sent letter left out, sent theirs later (1.150.0): a new draft of the same letter with only them in it, what
 * was chosen and typed for them as it was. They are carried over once, so nobody is written to twice by pressing twice.
 */
final class BulkLetterRest
{
    /** Never went: something was missing, they were taken off the list, or it was stopped before it got to them. */
    public const LEFT = [BulkLetterPerson::LEFT_OUT, BulkLetterPerson::CANCELLED];

    public function __construct(private readonly BulkLetterHost $host) {}

    /** The draft with them in it: the one already begun, or a new one. */
    public function of(BulkLetter $letter, string $askedBy): BulkLetter
    {
        return DB::transaction(function () use ($letter, $askedBy) {
            $sent = BulkLetter::query()->whereKey($letter->getKey())->lockForUpdate()->firstOrFail();
            if (! in_array($sent->status, [BulkLetter::SENT, BulkLetter::CANCELLED], true)) {
                throw new CannotDoThat($sent->status === BulkLetter::DRAFT ? 'This has not been sent.' : 'Wait until the others have gone.');
            }
            if (($next = $this->letterOf($sent)) !== null) {
                if ($next->status !== BulkLetter::DRAFT) {
                    throw new CannotDoThat('They were already sent theirs in a later letter.');
                }
                if ($next->asked_by !== $askedBy) {
                    throw new CannotDoThat('Somebody else is already getting these ready.');
                }

                return $next;
            }
            if ($sent->emptied_at !== null) {
                throw new CannotDoThat('What they were to get is no longer kept here. Start a new letter for them.');
            }
            $left = $sent->people()->whereIn('status', self::LEFT)->get();
            if ($sent->set('source') !== 'sheet') {
                $there = array_column($this->host->people($sent->subject_ref), 'ref');
                $left = $left->whereIn('person_ref', $there)->values();
            }
            if ($left->isEmpty()) {
                throw new CannotDoThat('There is nobody left to send this to.');
            }

            $setup = array_diff_key($sent->setup ?? [], ['signed_from' => 1]) + ['rest_of' => (string) $sent->getKey()];
            if (isset($setup['last_day']) && $this->host->endOf($setup['last_day']) < now()) {
                unset($setup['last_day']);
            }
            $draft = new BulkLetter(['subject_ref' => $sent->subject_ref, 'asked_by' => $askedBy, 'title' => $sent->title, 'status' => BulkLetter::DRAFT]);
            $draft->version()->associate($sent->version);
            $draft->setup = $setup;
            $draft->save();
            foreach ($left as $i => $person) {
                $draft->people()->create(['position' => $i + 1, 'person_ref' => $person->person_ref, 'status' => BulkLetterPerson::NEW,
                    'cells' => $person->cells, 'typed' => $person->typed]);
            }

            return $draft->refresh();
        });
    }

    /** The later letter they were carried over to, if there is one. */
    public function letterOf(BulkLetter $letter): ?BulkLetter
    {
        // What it is the rest of stands in its set-up, which is encrypted: a case has a handful of letters, not thousands.
        return BulkLetter::query()->where('subject_ref', $letter->subject_ref)->where('version_id', $letter->version_id)
            ->whereKeyNot($letter->getKey())->where('created_at', '>=', $letter->created_at)->oldest()->get()
            ->first(fn (BulkLetter $one) => $one->set('rest_of') === (string) $letter->getKey());
    }
}
