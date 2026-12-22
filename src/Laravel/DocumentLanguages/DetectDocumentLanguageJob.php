<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\DocumentLanguage;
use Throwable;

/**
 * Checks ONE product document's language and keeps the answer in the shared store (1.100.0, document-tools 07a1).
 *
 * A text PDF or Word file is told locally by ai-service's worker (no AI); a scan or photo costs one AI read of one page
 * there, cached by content hash. The check is queued in ai-service, so this job hands it over, then polls it by
 * re-queueing ITSELF 20 s later rather than holding a worker while ai-service works.
 *
 * WHICH AI JUSTIFICATION: a user acted (uploaded the document), and detection is what makes the "view translated" offer
 * appear; the owner accepted the cost ("AI use is fine"). The backfill runs it once per document, never on a timer.
 */
class DetectDocumentLanguageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const POLL_SECONDS = 20;

    /** Once: the store's attempt count and the backfill are the retry, so a broken file is not read four times. */
    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public string $ref, public int $poll = 0)
    {
        $queue = config('ai-client.document_languages.queue');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    public function handle(AiClient $ai, DocumentLanguages $store, DocumentLanguageSource $source): void
    {
        $kept = $store->for($this->ref);
        if ($kept?->isReady()) {
            return;
        }

        try {
            if ($kept?->status === StoredLanguage::PENDING && $this->poll > 0 && $kept->checkId !== null) {
                $check = $ai->documents()->languageStatus($kept->checkId);
            } else {
                $file = $source->bytes($this->ref);
                if ($file === null) {
                    $store->failed($this->ref, 'The file could not be fetched.');

                    return;
                }
                $check = $ai->documents()->language($file['bytes'], $file['name']);
            }
        } catch (Throwable $e) {
            report($e);
            $store->failed($this->ref, 'The language check could not be made: '.class_basename($e));

            return;
        }

        $this->keep($store, $check);
    }

    private function keep(DocumentLanguages $store, DocumentLanguage $check): void
    {
        if ($store->for($this->ref)?->isCorrected()) {
            return;   // a person answered while the check ran
        }
        if ($check->isReady()) {
            $store->remember($this->ref, $check->language, $check->confidence, $check->source ?? 'text');

            return;
        }
        if ($check->isFailed() || $check->id === '') {
            $store->failed($this->ref, $check->error ?: 'ai-service could not tell the language.');

            return;
        }

        $polls = max(1, (int) config('ai-client.document_languages.polls', 15));
        if ($this->poll >= $polls) {
            $store->failed($this->ref, 'ai-service did not answer in time.');

            return;
        }
        $store->pending($this->ref, $check->id);
        static::dispatch($this->ref, $this->poll + 1)->delay(now()->addSeconds(self::POLL_SECONDS));
    }
}
