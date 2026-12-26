<?php

namespace Shirahcan\AiClient\Laravel\PageTools;

use Illuminate\Support\Facades\Route;

/**
 * "Put these in order" on ai-ui's `PageTools` (1.129.0). A mount of its own, as {@see ScanSortingRoutes} is: putting pages
 * together costs nothing, reading them asks a model, and a product may want a switch for each.
 *
 *   Route::middleware(['auth:...', 'my-switch'])->group(fn () => PageOrderingRoutes::mount());   // ai/order-pages
 */
final class PageOrderingRoutes
{
    public const LIMITER = 'ai-order-pages';

    public static function mount(string $path = 'ai/order-pages', string $name = 'ai.order-pages'): void
    {
        $path = trim($path, '/');
        Route::post($path, [PageOrdering::class, 'store'])->middleware('throttle:'.self::LIMITER)->name($name.'.start');
        Route::get($path.'/{order}', [PageOrdering::class, 'show'])->middleware('throttle:'.PageToolRoutes::POLL_LIMITER)->name($name.'.show');
    }
}
