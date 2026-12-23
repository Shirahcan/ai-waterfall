<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The backfill (1.100.0, document-tools 07a1): queues a language check for every document the product holds that has
 * none yet. Chunked, resumable and idempotent: a ready or pending document is skipped, and a file that failed
 * `max_attempts` times is left alone, so running it twice queues nothing twice.
 *
 * A post-deploy play, run once by hand per product. Never scheduled: a timer is not a reader.
 */
class DetectDocumentLanguagesCommand extends Command
{
    protected $signature = 'ai:documents-detect-language
        {--dry-run : Count what would be queued, queue nothing}
        {--chunk=200 : Refs read per batch}
        {--limit=0 : Stop after queueing this many (0 = no limit)}
        {--text-before= : Only check again what was told from a document\'s text before this time (UTC); never a person\'s answer, and no AI is used}';

    private ?Carbon $textBefore = null;

    protected $description = 'Queue a language check for every product document that has none yet';

    /** @var array<string, true> refs this run already queued (or would queue) */
    private array $planned = [];

    public function handle(DocumentLanguages $store): int
    {
        if (! app()->bound(DocumentLanguageSource::class)) {
            $this->error('No DocumentLanguageSource is bound: this product has not wired the shared language store.');

            return self::FAILURE;
        }
        $source = app(DocumentLanguageSource::class);
        $chunk = max(1, (int) $this->option('chunk'));
        $limit = max(0, (int) $this->option('limit'));
        $maxAttempts = max(1, (int) config('ai-client.document_languages.max_attempts', 3));
        $dry = (bool) $this->option('dry-run');
        $this->planned = [];
        try {
            $this->textBefore = $this->option('text-before') ? Carbon::parse((string) $this->option('text-before'), 'UTC') : null;
        } catch (Throwable) {
            $this->error('--text-before is not a time I can read, e.g. "2026-12-23 03:16".');

            return self::FAILURE;
        }

        [$seen, $queued, $batch] = [0, 0, []];
        foreach ($source->refs() as $ref) {
            $batch[] = (string) $ref;
            if (count($batch) < $chunk) {
                continue;
            }
            [$seen, $queued] = $this->flush($store, $batch, $maxAttempts, $dry, $seen, $queued, $limit);
            $batch = [];
            if ($limit > 0 && $queued >= $limit) {
                break;
            }
        }
        if ($batch !== [] && ($limit === 0 || $queued < $limit)) {
            [$seen, $queued] = $this->flush($store, $batch, $maxAttempts, $dry, $seen, $queued, $limit);
        }

        $this->info(sprintf('%s %d of %d document(s) for a language check.', $dry ? 'Would queue' : 'Queued', $queued, $seen));

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $batch
     * @return array{int, int}
     */
    private function flush(DocumentLanguages $store, array $batch, int $maxAttempts, bool $dry, int $seen, int $queued, int $limit): array
    {
        $seen += count($batch);
        $refs = array_values(array_unique($batch));
        // One or the other: an unchecked scan costs an AI read, which a free second look at old texts must not start.
        $todo = $this->textBefore === null
            ? $store->unchecked($refs, $maxAttempts) : $store->toldFromTextBefore($refs, $this->textBefore);
        foreach ($todo as $ref) {
            if ($limit > 0 && $queued >= $limit) {
                break;
            }
            // A ref the source yields twice is planned once, also on a dry run (which writes no pending row).
            if (isset($this->planned[$ref])) {
                continue;
            }
            $this->planned[$ref] = true;
            if (! $dry) {
                if ($this->textBefore !== null) {
                    if (! $store->recheck($ref, $this->textBefore)) {
                        continue;   // a person answered since
                    }
                } else {
                    $store->queued($ref);
                }
                DetectDocumentLanguageJob::dispatch($ref);
            }
            $queued++;
        }

        return [$seen, $queued];
    }
}
