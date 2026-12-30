<?php

namespace Shirahcan\AiClient;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Shirahcan\AiClient\Laravel\Conversations\HeldConversations;

class AiClientServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ai-client.php', 'ai-client');

        $this->app->singleton(AiClient::class, function () {
            $key = (string) config('ai-client.trust_key', '');

            /*
             * ⚠ FAIL LOUDLY AT RESOLUTION, NOT SILENTLY AT THE FIRST CALL. An
             * unset trust key means this product was never issued one, or its env
             * did not reach the process - both are deployment mistakes, and both
             * are far cheaper to find at boot than as a 401 during a client's
             * question.
             *
             * Measured consequence of getting this wrong anyway: finance-suite
             * ran for weeks on production with no key, and because its callers
             * catch broadly, every AI feature it has degraded silently instead
             * of anybody being told.
             */
            if ($key === '') {
                throw new \RuntimeException(
                    'ai-client: AI_SERVICE_TRUST_KEY is not set. Issue one on the service '
                    .'with `php artisan ai:issue-key <product>` and put it in this app\'s .env.'
                );
            }

            $adminKey = (string) config('ai-client.admin_key', '');

            /*
             * ⚠ AN ADMIN KEY THAT EQUALS THE TRUST KEY IS REFUSED AT BOOT.
             *
             * It is the single most likely misconfiguration here - the same
             * value pasted into both env lines, or a `--admin` key set as
             * AI_SERVICE_TRUST_KEY - and it silently undoes the whole reason
             * there are two: every generation call this product makes would
             * then carry vault-administration rights. Nothing downstream could
             * detect it, because the service only sees one key either way.
             */
            if ($adminKey !== '' && hash_equals($key, $adminKey)) {
                throw new \RuntimeException(
                    'ai-client: AI_SERVICE_ADMIN_KEY must not be the same key as AI_SERVICE_TRUST_KEY. '
                    .'Mint a separate one with `php artisan ai:issue-key <product> --admin`. The key that '
                    .'travels on every generation call must not be able to administer the vault.'
                );
            }

            // The product's assistant, named once (1.56): every surface call speaks as it.
            return (new AiClient(
                baseUrl: (string) config('ai-client.base_url'),
                trustKey: $key,
                timeout: (int) config('ai-client.timeout', 60),
                adminKey: $adminKey,
            ))->forAssistant(config('ai-client.assistant.key'));
        });

        /*
         * ⚠ SCOPED, NOT A SINGLETON, AND THE DIFFERENCE IS LOAD-BEARING. `HeldConversations`
         * holds the conversations this REQUEST has read, so a list and then one of its rows
         * costs one call. A singleton would survive between requests in a long-lived worker
         * (Octane, a queue process), and the product would then render a title somebody
         * renamed an hour ago, or keep showing a thread retention has already erased. The
         * service is the authority; a copy that outlives the request is a second one.
         */
        $this->app->scoped(HeldConversations::class, fn () => new HeldConversations);
        // One a request, so the upload middleware hears what the route itself asked about.
        $this->app->scoped(\Shirahcan\AiClient\Laravel\DocumentQuality\DocumentQualities::class);
        // P21d: the same rule for turns - one read per request, never kept longer.
        $this->app->scoped(\Shirahcan\AiClient\Laravel\Conversations\HeldTurns::class, fn () => new \Shirahcan\AiClient\Laravel\Conversations\HeldTurns);

        // 1.51: live dictation. A product with DB-backed switches binds its own settings; this is the fallback.
        $this->app->bindIf(Laravel\Dictation\DictationSettings::class, Laravel\Dictation\ConfigDictationSettings::class);
        $this->app->bindIf(Laravel\Dictation\VoiceNoteSettings::class, Laravel\Dictation\ConfigVoiceNoteSettings::class);
        // 1.91: read aloud in the studio voice.
        $this->app->bindIf(Laravel\Speech\ReadAloudSettings::class, Laravel\Speech\ConfigReadAloudSettings::class);

        // 1.57: assistant spaces. A product with audiences or guests binds its own SpaceOwner.
        $this->app->bindIf(Laravel\Spaces\SpaceOwner::class, Laravel\Spaces\DefaultSpaceOwner::class);
        $this->app->bindIf(Laravel\Spaces\SpaceSettings::class, Laravel\Spaces\ConfigSpaceSettings::class);
        $this->app->bindIf(Laravel\Spaces\SpaceMessages::class, Laravel\Spaces\NeutralSpaceMessages::class);
    }

    public function boot(): void
    {
        /*
         * The tool host's throttle, keyed on the per-turn TOKEN: one runaway turn is capped
         * without starving every other user's turn behind the same ai-service host. A product
         * that defines its own `ai-tools` limiter keeps it.
         */
        if (RateLimiter::limiter(Laravel\Tools\ToolRoutes::LIMITER) === null) {
            RateLimiter::for(Laravel\Tools\ToolRoutes::LIMITER, fn ($request) => [
                Limit::perMinute(120)->by('ai-tools:'.sha1((string) $request->header('X-Ai-Tool-Token', 'manifest'))),
                Limit::perMinute(1200)->by('ai-tools-host:'.$request->ip()),
            ]);
        }

        // One phrase every 1.5 s per person is more than anyone speaks; a loop posting faster is not a person.
        if (RateLimiter::limiter(Laravel\Dictation\DictationRoutes::LIMITER) === null) {
            RateLimiter::for(Laravel\Dictation\DictationRoutes::LIMITER, fn ($request) => Limit::perMinute(40)
                ->by('dictation:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        }
        if (RateLimiter::limiter(Laravel\Speech\SpeechRoutes::LIMITER) === null) {
            RateLimiter::for(Laravel\Speech\SpeechRoutes::LIMITER, fn ($request) => Limit::perMinute(20)
                ->by('read-aloud:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        }
        if (RateLimiter::limiter(Laravel\Speech\SpeechRoutes::POLL_LIMITER) === null) {
            RateLimiter::for(Laravel\Speech\SpeechRoutes::POLL_LIMITER, fn ($request) => Limit::perMinute(300)
                ->by('read-aloud-poll:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        }

        // Twenty photos chosen at once is one press; every one is then asked after each second or two.
        foreach ([Laravel\PageTools\PageToolRoutes::LIMITER => 60, Laravel\PageTools\PageToolRoutes::POLL_LIMITER => 600,
            Laravel\PageTools\ScanSortingRoutes::LIMITER => 10, Laravel\PageTools\PageOrderingRoutes::LIMITER => 10,
            Laravel\DocumentQuality\UploadCheckRoutes::LIMITER => 120,
            Laravel\Documents\CompareRoutes::LIMITER => 10, Laravel\Documents\CompareRoutes::POLL_LIMITER => 120] as $limiter => $aMinute) {
            if (RateLimiter::limiter($limiter) === null) {
                RateLimiter::for($limiter, fn ($request) => Limit::perMinute($aMinute)
                    ->by($limiter.':'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
            }
        }

        if ($this->app->runningInConsole()) {
            $this->commands([Laravel\Tools\RegisterToolHostCommand::class, Laravel\Tasks\SyncTasksCommand::class, Laravel\Assistant\SyncAssistantCommand::class, Laravel\Assistant\SyncSpecializationsCommand::class, Laravel\Eval\EvalCommand::class, Laravel\Knowledge\KnowledgeSyncCommand::class, Laravel\DoctorCommand::class, Laravel\DocumentLanguages\DetectDocumentLanguagesCommand::class, Laravel\DocumentFingerprints\FingerprintDocumentsCommand::class, Laravel\TranslationPacks\PurgeTranslationPacksCommand::class, Laravel\BulkLetters\PurgeBulkLettersCommand::class]);
        }

        $this->publishes([
            __DIR__.'/../config/ai-client.php' => config_path('ai-client.php'),
        ], 'ai-client-config');

        // The console's default rewind-point store (1.71.0): published on request only, never auto-loaded, so a
        // product with its own store (Portify, growth-service) never gets the table.
        $this->publishes([
            __DIR__.'/../database/migrations/2026_11_13_000001_create_console_checkpoints_table.php' => database_path('migrations/2026_11_13_000001_create_console_checkpoints_table.php'),
        ], 'ai-client-console');

        // Each product document's language (1.100.0, document-tools 07a1): the shared store, published on request so a
        // product that does not show documents never gets the table.
        $this->publishes([
            __DIR__.'/../database/migrations/2026_12_21_000001_create_ai_document_languages_table.php' => database_path('migrations/2026_12_21_000001_create_ai_document_languages_table.php'),
            // 1.107.0: corrections, reports and each reader's language.
            __DIR__.'/../database/migrations/2026_12_22_000002_people_correct_document_languages.php' => database_path('migrations/2026_12_22_000002_people_correct_document_languages.php'),
        ], 'ai-client-document-languages');

        // Who started a document job in a chat (1.117.0): published on request.
        $this->publishes([
            __DIR__.'/../database/migrations/2026_12_26_000010_create_ai_document_jobs_table.php' => database_path('migrations/2026_12_26_000010_create_ai_document_jobs_table.php'),
        ], 'ai-client-document-jobs');
        // Whether each upload can be read (1.116.0). Published on request.
        $this->publishes([
            __DIR__.'/../database/migrations/2026_12_26_000002_create_ai_document_qualities_table.php' => database_path('migrations/2026_12_26_000002_create_ai_document_qualities_table.php'),
            // 1.138.0: an answer follows the file to wherever it is stored.
            __DIR__.'/../database/migrations/2026_12_26_000060_document_qualities_know_the_file.php' => database_path('migrations/2026_12_26_000060_document_qualities_know_the_file.php'),
        ], 'ai-client-document-quality');

        // What was read out of each document, and what a person said about it (1.118.0). Published on request.
        $this->publishes([
            __DIR__.'/../database/migrations/2026_12_26_000020_create_ai_document_facts_table.php' => database_path('migrations/2026_12_26_000020_create_ai_document_facts_table.php'),
        ], 'ai-client-document-facts');

        // Notes people leave on a page of a document, and the answers to them (1.121.0). Published on request.
        $this->publishes([
            __DIR__.'/../database/migrations/2026_12_26_000030_create_ai_document_notes_tables.php' => database_path('migrations/2026_12_26_000030_create_ai_document_notes_tables.php'),
        ], 'ai-client-document-notes');

        // Each product document's fingerprint (1.125.0): the same file sent twice. Published on request.
        $this->publishes([
            __DIR__.'/../database/migrations/2026_12_26_000001_create_ai_document_fingerprints_table.php' => database_path('migrations/2026_12_26_000001_create_ai_document_fingerprints_table.php'),
        ], 'ai-client-document-fingerprints');

        // Each product document's own words, encrypted, so its documents can be searched. Published on request.
        $this->publishes([
            __DIR__.'/../database/migrations/2026_12_26_000050_create_ai_document_texts_table.php' => database_path('migrations/2026_12_26_000050_create_ai_document_texts_table.php'),
        ], 'ai-client-document-search');

        // A document given to a human translator (1.127.0). Published on request.
        $this->publishes([
            __DIR__.'/../database/migrations/2026_12_26_000040_create_ai_translation_packs_table.php' => database_path('migrations/2026_12_26_000040_create_ai_translation_packs_table.php'),
        ], 'ai-client-translation-packs');

        // One letter for many people (1.132.0). Published on request; needs the fillable documents tables.
        $this->publishes([
            __DIR__.'/../database/migrations/2026_12_26_000050_create_ai_bulk_letters_tables.php' => database_path('migrations/2026_12_26_000050_create_ai_bulk_letters_tables.php'),
        ], 'ai-client-bulk-letters');

        // Fillable documents (1.108.0): templates, requests, answers and their trail. Published on request.
        $this->publishes([
            __DIR__.'/../database/migrations/2026_12_24_000001_create_fillable_documents_tables.php' => database_path('migrations/2026_12_24_000001_create_fillable_documents_tables.php'),
            // 1.153.0: logos and pictures placed on a document.
            __DIR__.'/../database/migrations/2026_12_30_000001_fillable_versions_know_their_pictures.php' => database_path('migrations/2026_12_30_000001_fillable_versions_know_their_pictures.php'),
        ], 'ai-client-fillable');

        // Each person's assistant panel state, on their account (1.104.0): published on request.
        $this->publishes([
            __DIR__.'/../database/migrations/2026_12_22_000001_create_ai_panel_states_table.php' => database_path('migrations/2026_12_22_000001_create_ai_panel_states_table.php'),
        ], 'ai-client-panel');
    }
}
