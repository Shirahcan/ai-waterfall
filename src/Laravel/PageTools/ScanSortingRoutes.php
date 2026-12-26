<?php

namespace Shirahcan\AiClient\Laravel\PageTools;

use Illuminate\Support\Facades\Route;

/**
 * "Sort into documents" on ai-ui's `PageTools` (1.124.0). A mount of its own, apart from {@see PageToolRoutes}: putting
 * pages together costs nothing, sorting a scan asks a model, and a product may want a switch for each.
 *
 *   Route::middleware(['auth:...', 'my-switch'])->group(fn () => ScanSortingRoutes::mount());   // ai/sort-scan
 */
final class ScanSortingRoutes
{
    public const LIMITER = 'ai-sort-scan';

    public static function mount(string $path = 'ai/sort-scan', string $name = 'ai.sort-scan'): void
    {
        $path = trim($path, '/');
        Route::post($path, [ScanSorting::class, 'store'])->middleware('throttle:'.self::LIMITER)->name($name.'.start');
        Route::get($path.'/{scan}', [ScanSorting::class, 'show'])->middleware('throttle:'.PageToolRoutes::POLL_LIMITER)->name($name.'.show');
    }
}
