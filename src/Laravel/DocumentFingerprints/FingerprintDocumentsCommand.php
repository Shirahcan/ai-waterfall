<?php

namespace Shirahcan\AiClient\Laravel\DocumentFingerprints;

use Illuminate\Console\Command;
use Shirahcan\AiClient\Laravel\DocumentLanguages\DocumentLanguageSource;
use Throwable;

/**
 * The backfill (1.114.0): fingerprints every document the product already holds, read through the same
 * DocumentLanguageSource its languages use. No AI. Resumable and safe to run again: a document that has a fingerprint is
 * not read, and one that failed `--attempts` times is left alone. Documents are named by ref only.
 *
 * A post-deploy play, run by hand. New documents are remembered as they arrive.
 */
class FingerprintDocumentsCommand extends Command
{
    protected $signature = 'ai:documents-fingerprint
        {--dry-run : Count what would be read, read nothing}
        {--chunk=200 : Refs looked up per batch}
        {--limit=0 : Stop after reading this many (0 = no limit)}
        {--attempts=3 : Leave a file alone once it failed this often}';

    protected $description = 'Fingerprint every product document that has none yet, so the same file sent twice can be told';

    public function handle(DocumentFingerprints $store): int
    {
        if (! app()->bound(DocumentLanguageSource::class)) {
            $this->error('No DocumentLanguageSource is bound: this product has not said where its documents are.');

            return self::FAILURE;
        }

        $source = app(DocumentLanguageSource::class);
        $limit = max(0, (int) $this->option('limit'));
        [$seen, $read, $failed, $batch] = [0, 0, 0, []];

        $flush = function () use (&$batch, &$seen, &$read, &$failed, $store, $source, $limit): bool {
            $seen += count($batch);
            [$refs, $batch] = [$batch, []];
            foreach ($store->unread($refs, max(1, (int) $this->option('attempts'))) as $ref) {
                if ($limit > 0 && $read + $failed >= $limit) {
                    return false;
                }
                if ($this->option('dry-run') || $this->fingerprint($store, $source, $ref)) {
                    $read++;
                } else {
                    $failed++;
                }
            }

            return true;
        };

        foreach ($source->refs() as $ref) {
            $batch[] = (string) $ref;
            if (count($batch) >= max(1, (int) $this->option('chunk')) && ! $flush()) {
                break;
            }
        }
        if ($batch !== []) {
            $flush();
        }

        $this->info($this->option('dry-run')
            ? "Would read {$read} of {$seen} document(s)."
            : "Fingerprinted {$read} of {$seen} document(s); {$failed} could not be read.");

        return self::SUCCESS;
    }

    private function fingerprint(DocumentFingerprints $store, DocumentLanguageSource $source, string $ref): bool
    {
        try {
            $bytes = (string) ($source->bytes($ref)['bytes'] ?? '');
        } catch (Throwable $e) {
            $this->warn($ref.': '.class_basename($e));
            $bytes = '';
        }

        if ($bytes === '') {
            $store->failed($ref);

            return false;
        }
        $store->remember($ref, $bytes);

        return true;
    }
}
