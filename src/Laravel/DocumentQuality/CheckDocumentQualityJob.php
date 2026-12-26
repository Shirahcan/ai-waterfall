<?php

namespace Shirahcan\AiClient\Laravel\DocumentQuality;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DocumentLanguageSource;
use Throwable;

/**
 * Can this upload be read (1.116.0)? Dispatch it when a person has just sent the document, and draw what
 * {@see DocumentQualities::notes()} says beside it. The file comes from the product's own DocumentLanguageSource, by the
 * same refs as its language.
 *
 * WHICH AI JUSTIFICATION: a user acted (sent this document), and the answer tells them while the paper is still in their
 * hand. ai-service measures first; a model looks once, only at a page the measuring was in doubt about.
 *
 * It hands the check over and looks again by re-queueing itself, so no worker waits. A failure is kept and shown to
 * nobody: the document is fine to use either way.
 */
class CheckDocumentQualityJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** The person is still on the page. */
    public const POLL_SECONDS = 5;

    /** ai-service's own limit on a document it is asked to look at. */
    public const MAX_BYTES = 15 * 1024 * 1024;

    private const POLLS = 36;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public string $ref, public int $poll = 0)
    {
        $queue = config('ai-client.document_quality.queue');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    public function handle(AiClient $ai, DocumentQualities $store, DocumentLanguageSource $source): void
    {
        try {
            $check = $this->poll > 0 ? $this->again($ai, $store) : $this->first($ai, $store, $source);
            if ($check === null) {
                return;
            }
            if ($check->isReady()) {
                $store->remember($this->ref, $check->metadata);
            } elseif ($check->isFailed() || $check->id === '' || $this->poll >= self::POLLS) {
                $store->failed($this->ref, $check->error ?: 'ai-service did not answer in time.');
            } else {
                $store->checking($this->ref, $check->id);
                static::dispatch($this->ref, $this->poll + 1)->delay(now()->addSeconds(self::POLL_SECONDS));
            }
        } catch (Throwable $e) {
            report($e);
            $store->failed($this->ref, 'The check could not be made: '.class_basename($e));
        }
    }

    private function first(AiClient $ai, DocumentQualities $store, DocumentLanguageSource $source): ?\Shirahcan\AiClient\DocumentToolRun
    {
        // A copy set aside by CheckUploads is ours, not the product's, and is gone once it has been read.
        $checks = app(UploadChecks::class);
        $file = UploadChecks::owns($this->ref) ? $checks->bytes($this->ref) : $source->bytes($this->ref);
        $checks->release($this->ref);
        // A Word or Excel file has nothing to be blurred, and one too large is not looked at: nothing is kept about either.
        if ($file === null || ! self::canBeChecked($file['bytes'])) {
            $store->forget($this->ref);

            return null;
        }
        $store->checking($this->ref, null, hash('sha256', $file['bytes']));

        return $ai->documents()->quality($file['bytes'], $file['name']);
    }

    /** Null when the row went meanwhile: the document was deleted, or replaced and is being checked anew. */
    private function again(AiClient $ai, DocumentQualities $store): ?\Shirahcan\AiClient\DocumentToolRun
    {
        $id = $store->state($this->ref)['check_id'] ?? null;

        return $id === null ? null : $ai->documents()->qualityStatus($id);
    }

    /** A picture or a PDF ai-service will take. A larger one was sent, refused and reported as an error on every upload (1.137.0). */
    public static function canBeChecked(string $bytes): bool
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            return false;
        }

        return str_starts_with($bytes, '%PDF-') || str_starts_with($bytes, "\xFF\xD8\xFF") || str_starts_with($bytes, "\x89PNG")
            || (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') || (substr($bytes, 4, 4) === 'ftyp');
    }
}
