<?php

namespace Shirahcan\AiClient\Laravel\DocumentSearch;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DocumentLanguageSource;
use Throwable;

/**
 * One document's words read and kept. Hands the file over, then looks again by queueing ITSELF rather than holding a worker.
 *
 * Justified AI: a person searched these documents. A file's own words cost nothing; a scan's are read once, ever.
 */
class ReadDocumentWordsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Somebody is waiting on the page: soon at first, then calmly for a long scan. About half an hour in all. */
    public const LOOKS = 120;

    /** Once: DocumentTexts counts the tries. */
    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public string $ref, public string $reading, public bool $withAi = true, public ?string $run = null, public int $look = 0)
    {
        $queue = config('ai-client.document_search.queue');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    public function handle(AiClient $ai, DocumentTexts $texts, DocumentLanguageSource $source): void
    {
        if (! $texts->isCurrent($this->ref, $this->reading)) {
            return;   // the file was deleted or replaced
        }
        try {
            if ($this->run !== null) {
                $words = $ai->documents()->wordsStatus($this->run);
            } else {
                $file = $source->bytes($this->ref);
                if ($file === null) {
                    $texts->fail($this->ref, $this->reading, 'The file could not be fetched.');

                    return;
                }
                $words = $ai->documents()->words($file['bytes'], $file['name'], $this->withAi);
            }
        } catch (Throwable $e) {
            report($e);
            $texts->fail($this->ref, $this->reading, 'The document could not be read: '.class_basename($e));

            return;
        }
        if ($words->isReady()) {
            $texts->keep($this->ref, $this->reading, $words);
        } elseif ($words->isPending() && $this->look < self::LOOKS) {
            $texts->touch($this->ref, $this->reading);
            static::dispatch($this->ref, $this->reading, $this->withAi, $words->id, $this->look + 1)->delay(now()->addSeconds($this->look < 6 ? 3 : 15));
        } else {
            $texts->fail($this->ref, $this->reading, $words->error ?? 'ai-service did not answer in time.', $words->isTheFilesFault());
        }
    }

    public function failed(?Throwable $e): void
    {
        app(DocumentTexts::class)->fail($this->ref, $this->reading, 'The reading stopped before it finished.');
    }
}
