<?php

namespace Shirahcan\AiClient\Laravel\TranslationPacks;

use Illuminate\Console\Command;

/** Schedule it daily in a product that asks for translations (1.127.0). No AI. */
class PurgeTranslationPacksCommand extends Command
{
    protected $signature = 'ai:translation-packs-purge {--days=30 : how long after it came to nothing}';

    protected $description = 'Delete the files of translation packs that were cancelled, declined or never answered';

    public function handle(TranslationPacks $packs): int
    {
        $this->info($packs->purge((int) $this->option('days')).' translation pack(s) emptied.');

        return self::SUCCESS;
    }
}
