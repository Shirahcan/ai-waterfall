<?php

namespace Shirahcan\AiClient\Laravel\BulkLetters;

use Illuminate\Console\Command;

/** Schedule it daily in a product that sends one letter to many people (1.132.0). No AI. */
class PurgeBulkLettersCommand extends Command
{
    protected $signature = 'ai:bulk-letters-purge {--days=30 : how long after a draft was left, or a letter was finished}';

    protected $description = 'Delete letters for many people that were never sent, and empty what sent ones were made from';

    public function handle(BulkLetters $letters): int
    {
        [$dropped, $emptied] = $letters->purge(max(1, (int) $this->option('days')));
        $this->info("{$dropped} draft(s) deleted, {$emptied} letter(s) emptied.");

        return self::SUCCESS;
    }
}
