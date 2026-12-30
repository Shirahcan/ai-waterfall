<?php

namespace Shirahcan\AiClient\Laravel\Fillable;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableRequest;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableVersion;

/**
 * Makes the finished document once everybody is done: answers and signatures set, the signing record added, stored and
 * hashed (fillable-documents 04b). No AI.
 *
 * ⚠ A failure leaves the request SEALING with every answer kept, never completed without its file. It is tried again
 * for a day, and dispatching this job again is always safe.
 */
final class SealFillableRequestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 12;

    public int $timeout = 180;

    public function __construct(public readonly string $requestId)
    {
        $queue = config('ai-client.fillable.queue');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600, 1800, 3600, 7200, 10800];
    }

    public function handle(AiClient $client, FillableFiles $files, FillableNotices $notices, SigningRecord $record, Trail $trail, DigitalSeal $seal): void
    {
        $request = FillableRequest::query()->find($this->requestId);
        if ($request === null || $request->status !== FillableRequest::SEALING) {
            return;
        }
        $version = $request->version;
        $pdf = $files->get($version->file_ref);
        if ($pdf === null || ! hash_equals($version->file_sha256, hash('sha256', $pdf))) {
            throw new RuntimeException("The stored document for request {$this->requestId} is missing or is not the one that was sent.");
        }
        if (! $trail->intact($request) || ! FillableRequests::answersUnchanged($request)) {
            throw new RuntimeException("The answers or the record of events for request {$this->requestId} were changed; it is not sealed.");
        }
        // Signed by hand: that paper is the document, and every answer is on it already.
        $paper = FillableRequests::paperOf($request);
        if ($paper !== null && (($pdf = $files->get($paper['ref'])) === null || ! hash_equals($paper['sha256'], hash('sha256', $pdf)))) {
            throw new RuntimeException("The copy signed on paper for request {$this->requestId} is missing or is not the one that came.");
        }
        $page = [];
        if (! ($letter = $request->isLetter())) { // a record of who signed has no place on what nobody signed
            $page = $record->build($request, $trail->head($request));
            $page['intro'] = trim(($page['intro'] ?? '').' '.$seal->howToCheck());
        }
        $filled = $client->documents()->fillPlaces($pdf, $paper !== null ? [] : (new AnswerSheet($request))->items($files), $page);
        $tight = $filled->tight;
        [$filled, $sealed] = $seal->onto($filled, $letter ? 'As it was sent' : 'Finished by everybody it was sent to');
        $ref = $files->put($filled->pdf, $request->title.'.pdf');

        $done = DB::transaction(function () use ($request, $filled, $tight, $sealed, $ref, $trail) {
            $row = FillableRequest::query()->whereKey($request->getKey())->lockForUpdate()->first();
            if ($row->status !== FillableRequest::SEALING) {
                return null;  // the same job ran twice at once; the first one's file stands
            }
            $row->update(['status' => FillableRequest::COMPLETED, 'ended_at' => now(), 'result_ref' => $ref, 'result_sha256' => $filled->sha256]);
            $trail->add($row, 'completed', details: array_filter(['result' => $filled->sha256, 'tight' => $tight, 'seal' => $sealed]));

            return $row;
        });
        if ($done !== null) {
            $notices->ended($done);
        }
    }
}
