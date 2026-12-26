<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Where ai-service lives
    |--------------------------------------------------------------------------
    |
    | Loopback, always. Siblings on this box reach each other via /etc/hosts, and
    | the service has no public server block by design - it holds every AI
    | provider key in the estate.
    |
    */

    'base_url' => env('AI_SERVICE_URL', 'http://127.0.0.1:8007'),

    /*
    | Issued BY the service (`php artisan ai:issue-key <product>`), because the
    | callee owns the key. This product never mints its own.
    */
    'trust_key' => env('AI_SERVICE_TRUST_KEY', ''),

    /*
    |--------------------------------------------------------------------------
    | The admin key (only for a product with an AI vault console)
    |--------------------------------------------------------------------------
    |
    | ⚠ A DIFFERENT KEY FROM `trust_key`, AND THE SEPARATION IS THE SAFETY
    | MODEL. Minted with `php artisan ai:issue-key <product> --admin`, and used
    | ONLY by `$ai->admin()`: credentials, sensitive clearances, spend caps, the
    | kill switch, and the trust keys other products call with.
    |
    | The ordinary trust key travels on every generation call this product
    | makes, so it is the key most likely to leak - one already did, into a chat
    | transcript, on 2026-10-12. If the vault answered to it, four plaintext
    | `.env` lines on one box would each be an estate-wide root key.
    |
    | Leave it unset in every product that has no AI admin console. The package
    | refuses to boot if it is set to the same value as the trust key.
    |
    */

    'admin_key' => env('AI_SERVICE_ADMIN_KEY', ''),

    /*
    | Generous: a waterfall that falls through several providers can legitimately
    | take tens of seconds. This is a backstop against a hung socket, not a
    | latency budget - the service enforces its own per-provider timeouts.
    */
    'timeout' => (int) env('AI_SERVICE_TIMEOUT', 60),

    /*
    | The chat tool host (`Laravel\Tools`, 1.29): the tools ai-service's chat engine calls
    | back. A DEPLOYMENT CREDENTIAL, not a gate: the shared signing secret (the same value as
    | this product's tool host row in ai-service's vault), the URL ai-service reaches this
    | backend on, and the product name ai-service knows this app by. Unset secret = every
    | tool call is refused. `php artisan ai:tools-register` writes the host row.
    */
    /*
    | Where this product's AI task templates live (`ai:tasks-sync`, 1.30): one Markdown file
    | per task. Null = `resources/ai-tasks` under the app.
    */
    'tasks' => [
        'path' => env('AI_TASKS_PATH'),
    ],

    /*
    | The product's assistant (1.56): ONE base assistant for every surface. `key` names it
    | (`AI_ASSISTANT=porter`); every call that names a surface (`$ai->surface('site_builder', ...)`) is
    | framed by ai-service with the assistant's identity, the product's knowledge and the rules true
    | everywhere. The names below are used ONCE, to create the record (`ai:assistant-sync`); after that
    | the record in ai-service is the authority and the console edits it. `surfaces` lists the
    | product's `Assistant\Surface` classes.
    */
    'assistant' => [
        'key'               => env('AI_ASSISTANT'),
        'display_name'      => env('AI_ASSISTANT_NAME'),
        'product_name'      => env('AI_ASSISTANT_PRODUCT_NAME'),
        'voice_persona_key' => env('AI_ASSISTANT_VOICE'),
        'surfaces'          => [],
    ],

    /*
    | Specializations (1.64): the product's catalogue (a class implementing
    | Shirahcan\AiClient\Assistant\SpecializationCatalogue) that `ai:specializations-sync` publishes.
    */
    'specializations' => [
        'catalogue' => null,
    ],

    /*
    | The assistant eval set `ai:eval` runs (1.31). Null = `tests/Eval/assistant_eval.json`.
    */
    'eval' => [
        'file' => env('AI_EVAL_FILE'),
    ],

    /*
    | Live dictation (1.51, `DictationRoutes::mount()`). These are the FALLBACK: a product whose switches
    | live in its database binds `DictationSettings` instead, so an admin flips the gate and changes the
    | minutes without a deploy. `product` prefixes the usage ledger's task (default: the app's name).
    */
    /*
    |--------------------------------------------------------------------------
    | Assistant spaces (1.57)
    |--------------------------------------------------------------------------
    |
    | The panel's data in ai-service, per person and audience (`AssistantRoutes::mount()`). This is the
    | FALLBACK switch; a product with DB-backed gates binds `Laravel\Spaces\SpaceSettings` instead.
    |
    */
    'spaces' => [
        'enabled' => (bool) env('AI_SPACES_ENABLED', false),
    ],

    'dictation' => [
        'enabled' => (bool) env('AI_DICTATION_ENABLED', false),
        'daily_minutes' => (int) env('AI_DICTATION_DAILY_MINUTES', 60),
        'product' => env('AI_DICTATION_PRODUCT'),
        // Where a person can dictate, by the product's own names. Empty = any lowercase word.
        'surfaces' => [],
        // 1.90: the voice note offered when live dictation is used up. A product with DB gates binds VoiceNoteSettings.
        'voice_notes' => [
            'enabled' => (bool) env('AI_VOICE_NOTES_ENABLED', false),
            'max_seconds' => (int) env('AI_VOICE_NOTES_MAX_SECONDS', 300),
            // The queue TranscribeAudioJob runs on; empty = the default queue.
            'queue' => env('AI_VOICE_NOTES_QUEUE'),
        ],
    ],

    // 1.91: an answer read aloud in the studio voice, one queued job per answer, polled. FALLBACK switch; a product
    // with DB-backed gates binds `Laravel\Speech\ReadAloudSettings`. The queue needs its OWN worker.
    'read_aloud' => [
        'enabled' => (bool) env('AI_READ_ALOUD_ENABLED', false),
        'voice' => env('AI_READ_ALOUD_VOICE'),
        'task' => env('AI_READ_ALOUD_TASK', 'read_aloud'),
        'queue' => env('AI_READ_ALOUD_QUEUE', 'speech'),
    ],

    // Each product document's language (1.100.0, document-tools 07a1). The queue is the product's own document lane
    // (Portify: `documents`); a queue no worker consumes never runs, so name one the product already serves.
    'document_languages' => [
        'queue' => env('AI_DOCUMENT_LANGUAGES_QUEUE'),
        // A check ai-service is still working on is polled this many times, 20 s apart, before it counts as failed.
        'polls' => (int) env('AI_DOCUMENT_LANGUAGES_POLLS', 15),
        // A file that failed this many times is left alone by the backfill (a broken file is not retried forever).
        'max_attempts' => (int) env('AI_DOCUMENT_LANGUAGES_MAX_ATTEMPTS', 3),
        // The languages a reader may view a document in, as codes ("en,fr,es"). Empty: every language in `Languages::ALL`.
        'targets' => env('AI_DOCUMENT_LANGUAGES_TARGETS', ''),
        // A translated scan comes back drawn again as the page it is (1.112.0), one vision call a page. Off: a clean
        // template. A product with its own switches sets this from one of them.
        'scans_keep_their_look' => (bool) env('AI_DOCUMENT_LANGUAGES_SCANS_KEEP_THEIR_LOOK', false),
    ],

    // Whether an upload can be read (1.116.0): the queue of the check. Somebody is waiting on the page, so not a slow lane.
    'document_quality' => [
        'queue' => env('AI_DOCUMENT_QUALITY_QUEUE'),
    ],

    // Searching a product's documents: the queue that has them read. Somebody is waiting on the page, so not a slow lane.
    'document_search' => [
        'queue' => env('AI_DOCUMENT_SEARCH_QUEUE'),
    ],

    // Fillable documents (1.108.0): the queue that makes the finished file. Empty: the default queue.
    'fillable' => [
        'queue' => env('AI_FILLABLE_QUEUE'),
    ],

    // A document given to a human translator (1.127.0). `disk` must be private; empty: the default one.
    'translation_packs' => [
        'queue' => env('AI_TRANSLATION_PACKS_QUEUE'),
        'disk' => env('AI_TRANSLATION_PACKS_DISK'),
        'link_days' => (int) env('AI_TRANSLATION_PACKS_LINK_DAYS', 30),
    ],

    // One letter for many people (1.132.0). `a_minute`: how many go out, so a mail provider's limit is never met.
    'bulk_letters' => [
        'queue' => env('AI_BULK_LETTERS_QUEUE'),
        'a_minute' => (int) env('AI_BULK_LETTERS_A_MINUTE', 30),
    ],

    // Each person's assistant panel state (1.104.0): pushed on the product's own per-person private channel ({id} is
    // the account id), as this event name. Portify authorises `user.{id}`.
    'panel' => [
        'channel' => env('AI_PANEL_CHANNEL', 'user.{id}'),
        'event' => env('AI_PANEL_EVENT', 'ai.panel.state'),
    ],

    'tools' => [
        'product'  => env('AI_TOOLS_PRODUCT', ''),
        'secret'   => env('AI_TOOLS_SECRET', env('AI_CHAT_TOOLS_SECRET', '')),
        'host_url' => env('AI_TOOLS_HOST_URL', env('AI_CHAT_TOOLS_HOST_URL', env('APP_URL', ''))),
    ],

    /*
    | Site management's AI console (ConsoleRoutes::mount). `actor` is an optional invokable
    | class naming who made a change; unset = the signed-in user's email.
    */
    'console' => [
        'actor' => env('AI_CONSOLE_ACTOR'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Deliberately absent
    |--------------------------------------------------------------------------
    |
    | ⚠ No provider names. No model ids. No rates. No API keys. The moment a
    | product's config names a model, that product has an opinion about routing
    | and the single source of truth has leaked back out of the service.
    |
    */

];
