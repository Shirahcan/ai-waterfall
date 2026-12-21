<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

use Illuminate\Console\Command;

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
        {--limit=0 : Stop after queueing this many (0 = no limit)}';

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
        foreach ($store->unchecked(array_values(array_unique($batch)), $maxAttempts) as $ref) {
            if ($limit > 0 && $queued >= $limit) {
                break;
            }
            // A ref the source yields twice is planned once, also on a dry run (which writes no pending row).
            if (isset($this->planned[$ref])) {
                continue;
            }
            $this->planned[$ref] = true;
            if (! $dry) {
                $store->queued($ref);
                DetectDocumentLanguageJob::dispatch($ref);
            }
            $queued++;
        }

        return [$seen, $queued];
    }
}
