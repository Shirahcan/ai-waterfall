<?php

namespace Shirahcan\AiClient\Laravel\Fillable;

use Illuminate\Support\Facades\DB;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableEvent;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableParticipant;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableRequest;

/**
 * Who did what, when and from where, in order (1.108.0, fillable-documents 04a).
 *
 * Each row carries the hash of the one before it, so a row changed, removed or moved in the database shows. The LAST
 * rows going missing cannot show from the rows alone: the finished document prints the last hash (head()), and
 * intact() takes it.
 */
final class Trail
{
    private const START = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * @param  array<string, mixed>  $details  never an answer: this is not encrypted
     * @param  array{actor?: string, ip?: string, agent?: string}  $from
     */
    public function add(FillableRequest $request, string $kind, ?FillableParticipant $who = null, array $details = [], array $from = []): FillableEvent
    {
        return DB::transaction(function () use ($request, $kind, $who, $details, $from) {
            // Two people can act at the same moment: the request row is the queue they wait in.
            FillableRequest::query()->whereKey($request->getKey())->lockForUpdate()->first();
            $last = FillableEvent::query()->where('request_id', $request->getKey())->orderByDesc('number')->first();
            $row = [
                'request_id' => (string) $request->getKey(),
                'number' => ($last?->number ?? 0) + 1,
                'participant_id' => $who?->getKey(),
                'kind' => $kind,
                'actor' => mb_substr((string) ($from['actor'] ?? $who?->name), 0, 200) ?: null,
                'ip' => $from['ip'] ?? null,
                'agent' => mb_substr((string) ($from['agent'] ?? ''), 0, 300) ?: null,
                'details' => $details === [] ? null : (string) json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'happened_at' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'previous' => $last?->hash ?? self::START,
            ];

            return FillableEvent::query()->create($row + ['hash' => self::hash($row)]);
        });
    }

    public function head(FillableRequest $request): string
    {
        return $request->events()->get()->last()?->hash ?? self::START;
    }

    /** @param  ?string  $head  the last hash kept elsewhere, when there is one */
    public function intact(FillableRequest $request, ?string $head = null): bool
    {
        [$previous, $number, $seen] = [self::START, 0, $head === null];
        foreach ($request->events()->get() as $event) {
            $row = $event->only(['request_id', 'number', 'participant_id', 'kind', 'actor', 'ip', 'agent', 'details', 'happened_at', 'previous']);
            if ($event->number !== ++$number || $event->previous !== $previous || ! hash_equals($event->hash, self::hash($row))) {
                return false;
            }
            $previous = $event->hash;
            $seen = $seen || $previous === $head;
        }

        return $seen;
    }

    private static function hash(array $row): string
    {
        ksort($row);

        return hash('sha256', (string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
