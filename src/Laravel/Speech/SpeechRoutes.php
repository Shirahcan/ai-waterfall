<?php

namespace Shirahcan\AiClient\Laravel\Speech;

use Illuminate\Support\Facades\Route;

/**
 * Read-aloud's routes (1.91), mounted by the product INSIDE its signed-in API group:
 *
 *   Route::middleware('auth:...')->group(fn () => SpeechRoutes::mount());   // ai/speech/reading...
 *
 * The switch and the voice come from {@see ReadAloudSettings}; bind a DB-backed one. The worker: a queue named by
 * `ai-client.read_aloud.queue` (default `speech`) needs its OWN worker, so a reading never waits behind other jobs.
 * The frontend is ai-ui's `StudioVoice` (start / poll / fetchClip / stop) passed as AssistantChat's `studioVoice`.
 */
final class SpeechRoutes
{
    /** 20 readings a minute per person, and polls are 0.5 s apart: 150 a minute covers two answers at once. */
    public const LIMITER = 'ai-read-aloud';

    public const POLL_LIMITER = 'ai-read-aloud-poll';

    public static function mount(string $path = 'ai/speech'): void
    {
        $path = trim($path, '/');
        Route::get($path.'/voices', [ReadAloudController::class, 'voices'])
            ->middleware('throttle:'.self::POLL_LIMITER)
            ->name('ai.speech.voices');
        Route::post($path.'/reading', [ReadAloudController::class, 'store'])
            ->middleware('throttle:'.self::LIMITER)
            ->name('ai.speech.reading.store');
        Route::get($path.'/reading/{id}', [ReadAloudController::class, 'show'])
            ->whereUuid('id')
            ->middleware('throttle:'.self::POLL_LIMITER)
            ->name('ai.speech.reading.show');
        Route::get($path.'/reading/{id}/clip/{index}', [ReadAloudController::class, 'clip'])
            ->whereUuid('id')
            ->whereNumber('index')
            ->middleware('throttle:'.self::POLL_LIMITER)
            ->name('ai.speech.reading.clip');
        Route::delete($path.'/reading/{id}', [ReadAloudController::class, 'destroy'])
            ->whereUuid('id')
            ->name('ai.speech.reading.destroy');
    }
}
