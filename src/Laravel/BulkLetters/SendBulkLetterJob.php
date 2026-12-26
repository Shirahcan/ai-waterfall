<?php

namespace Shirahcan\AiClient\Laravel\BulkLetters;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Shirahcan\AiClient\Laravel\Fillable\CannotDoThat;
use Shirahcan\AiClient\Laravel\Fillable\FillableRequests;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableParticipant as Part;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableRequest;
use Throwable;

/**
 * One person's copy, sent (1.132.0). No AI.
 *
 * ⚠ ONCE. The person's row is locked and has to be waiting still, and the request it makes is saved with it or not at
 * all, so a job that runs twice, or dies half way, never sends a second copy. The emails go after the save.
 */
final class SendBulkLetterJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    public int $timeout = 120;

    public function __construct(public readonly string $personId)
    {
        $queue = config('ai-client.bulk_letters.queue');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(FillableRequests $requests, BulkLetterHost $host): void
    {
        try {
            DB::transaction(function () use ($requests, $host) {
                [$letter, $person] = $this->waiting();
                if ($person !== null) {
                    $request = $this->make($letter, $person, $requests, $host);
                    $person->update(['status' => BulkLetterPerson::SENT, 'request_id' => $request->getKey(), 'sent_at' => now(), 'problem' => null]);
                }
            });
        } catch (CannotDoThat $e) {
            $this->end(BulkLetterPerson::FAILED, $e->getMessage());

            return;
        }
        $this->end();
    }

    public function failed(?Throwable $e): void
    {
        $this->end(BulkLetterPerson::FAILED, 'It could not be sent just now. Try again in a few minutes.');
    }

    /** @return array{0: ?BulkLetter, 1: ?BulkLetterPerson} */
    private function waiting(): array
    {
        $letterId = BulkLetterPerson::query()->whereKey($this->personId)->value('letter_id');
        $letter = BulkLetter::query()->whereKey($letterId)->lockForUpdate()->first();
        $person = BulkLetterPerson::query()->whereKey($this->personId)->lockForUpdate()->first();

        return $letter?->status === BulkLetter::SENDING && $person?->status === BulkLetterPerson::WAITING ? [$letter, $person] : [$letter, null];
    }

    private function make(BulkLetter $letter, BulkLetterPerson $person, FillableRequests $requests, BulkLetterHost $host): FillableRequest
    {
        $ready = $person->ready;
        $people = [];
        foreach ($letter->parts() as $key) {
            $role = $letter->set('roles')[$key];
            // The sender first and the person last, so nobody is asked to sign what somebody before them may refuse.
            [$who, $position] = match ($role['is']) {
                'me' => [$host->me($letter->asked_by), 1],
                'each' => [['name' => $ready['name'], 'email' => $ready['email']], 3],
                default => [['name' => $role['name'], 'email' => $role['email']], 2],
            };
            $people[] = ['role' => $key, 'does' => Part::COMPLETE, 'position' => $position] + $who;
        }
        $signers = count($people);
        if ($letter->partOf('each') === null) {
            $people[] = ['name' => $ready['name'], 'email' => $ready['email'], 'does' => Part::COPY, 'position' => 3];
        }
        $day = $letter->set('last_day');
        $request = $requests->draft($letter->version, $letter->asked_by, $letter->title, $people, [
            'subject_ref' => $letter->subject_ref, 'message' => $letter->set('message'),
            'ordering' => $signers > 1 ? FillableRequest::IN_ORDER : FillableRequest::TOGETHER,
            'expires_at' => $day !== null && $signers > 0 ? $host->endOf($day) : null,
        ]);
        $requests->prefill($request, $ready['answers']);
        $me = $host->me($letter->asked_by);
        $from = $letter->set('signed_from', []) + ['actor' => $me['name']];
        $request = $requests->send($request, $from, $signers === 0);

        if ($letter->set('sign') && ($mine = $letter->partOf('me')) !== null) {
            $mark = $host->mark($letter->subject_ref, $letter->asked_by) ?? throw new CannotDoThat('Your saved signature is no longer there. Save it again, then try again.');
            $sender = $request->participants()->where('role_key', $mine)->firstOrFail();
            $requests->answer($sender, array_fill_keys(BulkLetters::places($letter), $mark));
            $request = $requests->finish($sender, BulkLetters::SIGN_WORDS, ['how' => 'signed in to their account', 'signature' => 'their saved signature, put on each copy when they were sent'], $from);
        }

        return $request;
    }

    /** What became of this one, and the end of the whole once nobody is waiting. */
    private function end(?string $status = null, ?string $problem = null): void
    {
        DB::transaction(function () use ($status, $problem) {
            [$letter, $person] = $this->waiting();
            if ($status !== null) {
                $person?->update(['status' => $status, 'problem' => mb_substr((string) $problem, 0, 500)]);
            }
            if ($letter?->status === BulkLetter::SENDING && $letter->people()->where('status', BulkLetterPerson::WAITING)->doesntExist()) {
                $letter->update(['status' => BulkLetter::SENT, 'ended_at' => now()]);
            }
        });
    }
}
