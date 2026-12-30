<?php

namespace Shirahcan\AiClient\Laravel\Fillable;

use Closure;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableAnswer;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableParticipant;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableRequest;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableVersion;

/**
 * A document's journey: draft, sent, each person in turn, sealed (1.108.0, fillable-documents 04b).
 *
 * WHO MAY CALL WHAT is the product's door, not this class's: it is given a participant the product already identified.
 * What it does hold: nobody answers for somebody else, nobody acts out of turn or after the end, nobody finishes with
 * something missing, and a signature only ever comes from the person themself.
 *
 * ⚠ Every step locks the request first, so two people finishing at once cannot both be "not the last one".
 */
final class FillableRequests
{
    /** The event of a copy signed by hand. */
    public const ON_PAPER = 'on_paper';

    public function __construct(private readonly Trail $trail, private readonly FillableNotices $notices) {}

    /**
     * @param  list<array{name: string, role?: ?string, email?: ?string, person_ref?: ?string, does?: string, position?: int, on_behalf_of?: ?string}>  $people
     * @param  array{subject_ref?: ?string, message?: ?string, ordering?: string, expires_at?: ?DateTimeInterface}  $options
     */
    public function draft(FillableVersion $version, string $senderRef, string $title, array $people, array $options = []): FillableRequest
    {
        $roles = array_column($version->roles, 'name', 'key');
        $needed = array_unique(array_filter(array_map(fn ($b) => $b['role'] ?? null, $version->blanks)));
        $given = [];
        foreach ($people as $person) {
            $does = $person['does'] ?? FillableParticipant::COMPLETE;
            if (trim($person['name'] ?? '') === '') {
                throw new CannotDoThat('Each person needs a name.');
            }
            if (! in_array($does, [FillableParticipant::COMPLETE, FillableParticipant::APPROVE, FillableParticipant::COPY], true)) {
                throw new CannotDoThat("What {$person['name']} should do is not known.");
            }
            if ($does !== FillableParticipant::COMPLETE) {
                continue;
            }
            $role = $person['role'] ?? null;
            if ($role === null || ! in_array($role, $needed, true)) {
                throw new CannotDoThat("There is nothing in this document for {$person['name']} to fill in.");
            }
            if (isset($given[$role])) {
                throw new CannotDoThat("Only one person can be \"{$roles[$role]}\".");
            }
            $given[$role] = true;
        }
        foreach ($needed as $role) {
            if (! isset($given[$role])) {
                throw new CannotDoThat("Say who \"{$roles[$role]}\" is.");
            }
        }
        $ordering = $options['ordering'] ?? FillableRequest::TOGETHER;
        if (! in_array($ordering, [FillableRequest::TOGETHER, FillableRequest::IN_ORDER], true)) {
            throw new CannotDoThat('Send it to everybody together, or one after another.');
        }

        return DB::transaction(function () use ($version, $senderRef, $title, $people, $options, $ordering) {
            $request = FillableRequest::query()->create(['version_id' => $version->getKey(), 'sender_ref' => $senderRef,
                'title' => mb_substr(trim($title), 0, 200), 'status' => FillableRequest::DRAFT, 'ordering' => $ordering]
                + array_intersect_key($options, array_flip(['subject_ref', 'message', 'expires_at'])));
            foreach (array_values($people) as $i => $person) {
                $does = $person['does'] ?? FillableParticipant::COMPLETE;
                $request->participants()->create(['role_key' => $does === FillableParticipant::COMPLETE ? $person['role'] : null,
                    'does' => $does, 'position' => $person['position'] ?? $i + 1, 'status' => FillableParticipant::WAITING]
                    + array_intersect_key($person, array_flip(['name', 'email', 'person_ref', 'on_behalf_of'])));
            }

            return $request;
        });
    }

    /**
     * Answers put in for somebody before it is sent: the sender's own blanks, facts the product knows, or an
     * assistant's suggestions (which the person must confirm by answering). Never a signature.
     *
     * @param  array<string, mixed>  $values  blank id => value
     */
    public function prefill(FillableRequest $request, array $values, string $source = FillableAnswer::SENDER): void
    {
        $this->step($request, [FillableRequest::DRAFT], function (FillableRequest $request) use ($values, $source) {
            if (! in_array($source, [FillableAnswer::SENDER, FillableAnswer::FACT, FillableAnswer::SUGGESTED], true)) {
                throw new CannotDoThat('Only the person themself can answer as themself.');
            }
            $sheet = new AnswerSheet($request);
            foreach ($values as $id => $value) {
                $blank = $sheet->blank((string) $id) ?? throw new CannotDoThat('That blank is not in this document.');
                if (in_array($blank['type'], Layout::PERSONAL, true)) {
                    throw new CannotDoThat("Only the person themself can sign \"{$blank['label']}\".");
                }
                $this->put($request, $sheet, $blank, $value, $source, null);
            }
        });
    }

    /**
     * @param  array{actor?: string, ip?: string, agent?: string}  $from
     * @param  bool  $asLetter  nobody fills it in, signs or approves it: it is made and given to them as it is (1.132.0).
     *                          Said on purpose, so a forgotten signer is still refused
     */
    public function send(FillableRequest $request, array $from = [], bool $asLetter = false): FillableRequest
    {
        return $this->step($request, [FillableRequest::DRAFT], function (FillableRequest $request) use ($from, $asLetter) {
            if ($request->expires_at?->isPast()) {
                throw new CannotDoThat('The last day to finish has already passed.');
            }
            $missing = (new AnswerSheet($request))->missing(null);
            if ($missing !== []) {
                throw new CannotDoThat('Finish your own part first: '.implode(' ', $missing), $missing);
            }
            if ($request->participants()->doesntExist() || (! $asLetter && $request->isLetter())) {
                throw new CannotDoThat('Add somebody to fill it in, sign it or approve it.');
            }
            $request->update(['status' => FillableRequest::SENT, 'sent_at' => now()]);
            $this->trail->add($request, 'sent', details: ['document' => $request->version->file_sha256, 'version' => $request->version->number,
                'answers' => self::fingerprint($request, null)], from: $from);
            $this->inviteNext($request);
        });
    }

    public function opened(FillableParticipant $participant, array $from = []): void
    {
        $this->turn($participant, function (FillableRequest $request, FillableParticipant $who) use ($from) {
            if ($who->opened_at === null) {
                $who->update(['opened_at' => now()]);
                $this->trail->add($request, 'opened', $who, from: $from);
            }
        });
    }

    /**
     * Saves answers as the person goes. Only their own blanks.
     *
     * @param  array<string, mixed>  $values  blank id => value; null clears it
     */
    public function answer(FillableParticipant $participant, array $values): void
    {
        $this->turn($participant, function (FillableRequest $request, FillableParticipant $who) use ($values) {
            $sheet = new AnswerSheet($request);
            foreach ($values as $id => $value) {
                $blank = $sheet->blank((string) $id);
                if ($blank === null || $who->does !== FillableParticipant::COMPLETE || ($blank['role'] ?? null) !== $who->role_key) {
                    throw new CannotDoThat('That is not yours to fill in.');
                }
                $this->put($request, $sheet, $blank, $value, FillableAnswer::PERSON, $who);
            }
        });
    }

    /**
     * This person has finished: they filled in and signed their part, or approved it.
     *
     * @param  string  $agreedTo  the exact words they agreed to on the button or tick box, kept in the trail
     * @param  array<string, mixed>  $identity  how the product knew it was them ("emailed link and one-time code")
     */
    public function finish(FillableParticipant $participant, string $agreedTo, array $identity = [], array $from = []): FillableRequest
    {
        return $this->turn($participant, function (FillableRequest $request, FillableParticipant $who) use ($agreedTo, $identity, $from) {
            if ($who->does === FillableParticipant::COMPLETE) {
                $missing = (new AnswerSheet($request))->missing($who->role_key);
                if ($missing !== []) {
                    throw new CannotDoThat(implode(' ', $missing), $missing);
                }
            }
            $who->update(['status' => FillableParticipant::DONE, 'done_at' => now(), 'identity' => $identity ?: null]);
            $this->trail->add($request, $who->does === FillableParticipant::APPROVE ? 'approved' : 'finished', $who, array_filter([
                'agreed_to' => $agreedTo, 'identity' => $identity, 'on_behalf_of' => $who->on_behalf_of,
                'answers' => self::fingerprint($request, $who),
            ]), $from);
            $this->inviteNext($request);
        });
    }

    /**
     * This person signed a printed copy by hand, and somebody at the product looked at it (1.151.0). That paper is the
     * finished document, so everybody else must have signed first: only the last one can sign on paper.
     *
     * ⚠ The product keeps the PDF itself (`$ref`, {@see FillableFiles}) and calls this only once a PERSON has looked at
     * it: nothing here can tell whether there is a signature on it. What they had filled in on the screen is not used.
     *
     * @param  array<string, mixed>  $identity  how it came and who looked at it, in the product's words
     */
    public function onPaper(FillableParticipant $participant, string $ref, string $sha256, array $identity, array $from = []): FillableRequest
    {
        return $this->turn($participant, function (FillableRequest $request, FillableParticipant $who) use ($ref, $sha256, $identity, $from) {
            if ($who->does !== FillableParticipant::COMPLETE) {
                throw new CannotDoThat("{$who->name} was not asked to sign this document.");
            }
            if (($first = $this->othersLeft($request, $who)) !== []) {
                throw new CannotDoThat(implode(' and ', $first).(count($first) === 1 ? ' has' : ' have').' not signed yet. A copy signed on paper can only be taken once everybody else has.');
            }
            $who->update(['status' => FillableParticipant::DONE, 'done_at' => now(), 'identity' => $identity ?: null]);
            $this->trail->add($request, self::ON_PAPER, $who, array_filter(['paper' => $sha256, 'ref' => $ref, 'identity' => $identity, 'on_behalf_of' => $who->on_behalf_of]), $from);
            $this->inviteNext($request);
        });
    }

    /** @return list<string> who still has to answer besides this person */
    public function othersLeft(FillableRequest $request, FillableParticipant $who): array
    {
        return $request->participants()->whereKeyNot($who->getKey())->where('does', '!=', FillableParticipant::COPY)
            ->whereIn('status', [FillableParticipant::WAITING, FillableParticipant::INVITED])->pluck('name')->all();
    }

    /** The copy that somebody signed by hand, when the document ended that way. @return array{ref: string, sha256: string}|null */
    public static function paperOf(FillableRequest $request): ?array
    {
        $details = (array) json_decode((string) $request->events()->where('kind', self::ON_PAPER)->get()->last()?->details, true);

        return isset($details['ref'], $details['paper']) ? ['ref' => (string) $details['ref'], 'sha256' => (string) $details['paper']] : null;
    }

    public function decline(FillableParticipant $participant, string $reason, array $from = []): FillableRequest
    {
        return $this->turn($participant, function (FillableRequest $request, FillableParticipant $who) use ($reason, $from) {
            $who->update(['status' => FillableParticipant::DECLINED, 'done_at' => now()]);
            $this->end($request, FillableRequest::DECLINED, $reason, $who, $from);
        });
    }

    public function cancel(FillableRequest $request, string $reason, array $from = []): FillableRequest
    {
        return $this->step($request, [FillableRequest::DRAFT, FillableRequest::SENT],
            fn (FillableRequest $request) => $this->end($request, FillableRequest::CANCELLED, $reason, null, $from));
    }

    /**
     * The document goes to another address, for somebody who was written down wrong (1.147.0). Nobody else signs again.
     *
     * ⚠ What was filled in by whoever opened the old address is taken out: it was not this person's.
     * Closing the old way in (a link, an account) is the product's: do it in the same transaction.
     */
    public function readdress(FillableParticipant $participant, string $email, array $from = []): FillableRequest
    {
        $email = trim($email);

        return $this->step($participant->request, [FillableRequest::SENT], function (FillableRequest $request) use ($participant, $email, $from) {
            $who = $request->participants()->whereKey($participant->getKey())->firstOrFail();
            if ($request->expires_at?->isPast()) {
                throw new CannotDoThat('The last day to finish this document has passed.');
            }
            if (in_array($who->status, [FillableParticipant::DONE, FillableParticipant::DECLINED], true)) {
                throw new CannotDoThat("{$who->name} has already answered, so the address cannot be changed.");
            }
            if ((string) $who->person_ref !== '') {
                throw new CannotDoThat("{$who->name} signs with their own account, so there is no address to change.");
            }
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new CannotDoThat('That is not a valid email address.');
            }
            if (strcasecmp($email, trim((string) $who->email)) === 0) {
                throw new CannotDoThat("{$who->name} already has that address.");
            }
            $request->answers()->where('participant_id', $who->getKey())->where('source', FillableAnswer::PERSON)->delete();
            $was = $who->email;
            $invited = $who->status === FillableParticipant::INVITED;
            $who->update(['email' => $email, 'opened_at' => null] + ($invited ? ['invited_at' => now()] : []));
            $this->trail->add($request, 'readdressed', $who, ['was' => $was, 'now' => $email], $from);
            if ($invited) {
                DB::afterCommit(fn () => $this->invite($who));
            }
        });
    }

    /**
     * Another last day, or none, also once the last one has passed (1.147.0). What people signed stands. When it had
     * ended, whoever had not answered was told they need not sign, so they are asked again.
     */
    public function moreTime(FillableRequest $request, ?DateTimeInterface $until, array $from = []): FillableRequest
    {
        return $this->step($request, [FillableRequest::SENT, FillableRequest::EXPIRED], function (FillableRequest $request) use ($until, $from) {
            if ($until !== null && $until->getTimestamp() <= now()->getTimestamp()) {
                throw new CannotDoThat('The new last day must be after today.');
            }
            $ended = $request->status === FillableRequest::EXPIRED;
            $request->update(['status' => FillableRequest::SENT, 'expires_at' => $until, 'ended_at' => null, 'end_reason' => null]);
            $this->trail->add($request, 'more_time', details: ['until' => $until?->format('Y-m-d H:i')], from: $from);
            foreach ($ended ? $request->participants()->where('status', FillableParticipant::INVITED)->get() : [] as $who) {
                $who->update(['invited_at' => now()]);
                DB::afterCommit(fn () => $this->invite($who));
            }
        });
    }

    /** Ends every sent request past its day. Safe to run as often as a product likes; returns how many ended. */
    public function expireDue(): int
    {
        $due = FillableRequest::query()->where('status', FillableRequest::SENT)->where('expires_at', '<=', now())->pluck('id');
        $ended = 0;
        foreach ($due as $id) {
            try {
                $this->step(FillableRequest::query()->findOrFail($id), [FillableRequest::SENT],
                    fn (FillableRequest $request) => $this->end($request, FillableRequest::EXPIRED, null, null, []));
                $ended++;
            } catch (CannotDoThat) {
                // Finished or cancelled a moment ago: nothing to expire.
            }
        }

        return $ended;
    }

    private function put(FillableRequest $request, AnswerSheet $sheet, array $blank, mixed $value, string $source, ?FillableParticipant $who): void
    {
        $blank = $sheet->blank($sheet->first($blank['id'])) ?? $blank;  // a repeat is answered where it is first asked
        $fault = AnswerSheet::fault($blank, $value);
        if ($fault !== null) {
            throw new CannotDoThat($fault, [$blank['id'] => $fault]);
        }
        $save = fn (string $id, mixed $value) => $request->answers()->updateOrCreate(['blank_id' => $id],
            ['value' => $value === '' ? null : $value, 'source' => $source, 'participant_id' => $who?->getKey()]);
        $save($blank['id'], $value);
        if ($value === true) {
            foreach ($sheet->rivals($blank['id']) as $other) {
                $save($other, false);
            }
        }
    }

    /** The last person's finish makes it ready to seal; otherwise whoever's turn it is hears about it. */
    private function inviteNext(FillableRequest $request): void
    {
        $open = $request->participants()->where('does', '!=', FillableParticipant::COPY)
            ->whereIn('status', [FillableParticipant::WAITING, FillableParticipant::INVITED])->get();
        if ($open->isEmpty()) {
            $request->update(['status' => FillableRequest::SEALING]);
            SealFillableRequestJob::dispatch((string) $request->getKey())->afterCommit();

            return;
        }
        $turn = $request->ordering === FillableRequest::IN_ORDER ? $open->where('position', $open->min('position')) : $open;
        foreach ($turn->where('status', FillableParticipant::WAITING) as $who) {
            $who->update(['status' => FillableParticipant::INVITED, 'invited_at' => now()]);
            $this->trail->add($request, 'invited', $who);
            DB::afterCommit(fn () => $this->invite($who));
        }
    }

    /** Somebody who finished, or a request that ended, before the sending was saved is not asked to sign (1.132.0). */
    private function invite(FillableParticipant $who): void
    {
        $now = $who->fresh();
        if ($now?->status === FillableParticipant::INVITED && $now->request->status === FillableRequest::SENT) {
            $this->notices->invite($now);
        }
    }

    private function end(FillableRequest $request, string $status, ?string $reason, ?FillableParticipant $who, array $from): void
    {
        $sent = $request->status !== FillableRequest::DRAFT;
        $request->update(['status' => $status, 'ended_at' => now(), 'end_reason' => $reason === null ? null : mb_substr($reason, 0, 500)]);
        $this->trail->add($request, $status, $who, array_filter(['reason' => $reason]), $from);
        if ($sent) {
            DB::afterCommit(fn () => $this->notices->ended($request));
        }
    }

    /** Whether every person's answers are still the ones they finished with. */
    public static function answersUnchanged(FillableRequest $request): bool
    {
        foreach ($request->events()->whereIn('kind', ['sent', 'finished'])->get() as $event) {
            $who = $event->kind === 'sent' ? null : $request->participants()->whereKey($event->participant_id)->first();
            $kept = json_decode((string) $event->details, true)['answers'] ?? '';
            if (! hash_equals($kept, self::fingerprint($request, $who))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The answers to one role's blanks as one hash, taken when that person finished (null: the sender's own, taken when
     * it was sent). By role, not by who saved it, so an answer the product filled in and they left as it was counts.
     */
    private static function fingerprint(FillableRequest $request, ?FillableParticipant $who): string
    {
        $theirs = array_keys(array_filter($request->version->blanksById(), fn ($b) => ($b['role'] ?? null) === $who?->role_key));
        $answers = $request->answers()->whereIn('blank_id', $theirs)->orderBy('blank_id')->get()
            ->map(fn (FillableAnswer $a) => [$a->blank_id, $a->value])->all();

        return hash('sha256', (string) json_encode($answers, JSON_UNESCAPED_UNICODE));
    }

    /** @param  Closure(FillableRequest, FillableParticipant): void  $do */
    private function turn(FillableParticipant $participant, Closure $do): FillableRequest
    {
        return $this->step($participant->request, [FillableRequest::SENT], function (FillableRequest $request) use ($participant, $do) {
            $who = $request->participants()->whereKey($participant->getKey())->firstOrFail();
            if ($request->expires_at?->isPast()) {
                throw new CannotDoThat('The last day to finish this document has passed.');
            }
            match ($who->status) {
                FillableParticipant::INVITED => $do($request, $who),
                FillableParticipant::WAITING => throw new CannotDoThat('It is not your turn yet. You will hear when it is.'),
                default => throw new CannotDoThat('You have already finished your part.'),
            };
        });
    }

    /**
     * @param  list<string>  $from
     * @param  Closure(FillableRequest): void  $do
     */
    private function step(FillableRequest $request, array $from, Closure $do): FillableRequest
    {
        return DB::transaction(function () use ($request, $from, $do) {
            $row = FillableRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
            if (! in_array($row->status, $from, true)) {
                throw new CannotDoThat(match ($row->status) {
                    FillableRequest::DRAFT => 'This document has not been sent yet.',
                    FillableRequest::SENT => 'This document has already been sent.',
                    FillableRequest::SEALING, FillableRequest::COMPLETED => 'Everybody has finished this document.',
                    FillableRequest::DECLINED => 'Somebody declined this document.',
                    FillableRequest::EXPIRED => 'The last day to finish this document has passed.',
                    default => 'This document was cancelled.',
                });
            }
            $do($row);

            return $row;
        });
    }
}
