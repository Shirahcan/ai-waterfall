<?php

namespace Shirahcan\AiClient\Laravel\Documents;

use Illuminate\Support\Facades\Route;

/**
 * What ai-ui's `CompareTool` and `CompareView` call (1.119.0), mounted by the product INSIDE its signed-in group and
 * behind its own switch and permission:
 *
 *   Route::middleware(['auth:...', 'my-switch'])->group(fn () => CompareRoutes::mount());   // ai/compare/...
 *
 * Two files the person brings need nothing else. For two files the PRODUCT holds (two agreements of a case), add one
 * route of your own: check that they may open both, read the bytes, and return `Comparisons::start()`. The two GET routes
 * here then follow that one too.
 */
final class CompareRoutes
{
    public const LIMITER = 'ai-compare';

    public const POLL_LIMITER = 'ai-compare-poll';

    public static function mount(string $path = 'ai/compare', string $name = 'ai.compare'): void
    {
        $path = trim($path, '/');
        Route::post($path, [ComparisonsController::class, 'start'])->middleware('throttle:'.self::LIMITER)->name($name.'.start');
        Route::middleware('throttle:'.self::POLL_LIMITER)->group(function () use ($path, $name) {
            Route::get($path.'/{comparison}', [ComparisonsController::class, 'show'])->name($name.'.show');
            Route::get($path.'/{comparison}/file', [ComparisonsController::class, 'file'])->name($name.'.file');
        });
    }
}
