<?php

namespace Shirahcan\AiClient\Laravel\PageTools;

use Illuminate\Support\Facades\Route;

/**
 * What ai-ui's `PageTools` screen calls (1.116.0), mounted by the product INSIDE its signed-in group and behind its own
 * switch and permission:
 *
 *   Route::middleware(['auth:...', 'my-switch'])->group(fn () => PageToolRoutes::mount());   // ai/page-tools/...
 *
 * Nothing is kept by the product: the person downloads what they made, or the product takes it with
 * `documents()->pagesFile($id, $output)` once {@see PageToolRuns::isFor()} says it is theirs.
 */
final class PageToolRoutes
{
    public const LIMITER = 'ai-page-tools';

    public const POLL_LIMITER = 'ai-page-tools-poll';

    public static function mount(string $path = 'ai/page-tools', string $name = 'ai.page-tools'): void
    {
        $path = trim($path, '/');
        foreach (['pages', 'photo'] as $tool) {
            Route::post("{$path}/{$tool}", [PageToolsController::class, $tool])->middleware('throttle:'.self::LIMITER)->name("{$name}.{$tool}");
        }
        Route::get($path.'/{tool}/{id}', [PageToolsController::class, 'show'])
            ->whereIn('tool', ['pages', 'photo'])->middleware('throttle:'.self::POLL_LIMITER)->name($name.'.show');
        Route::get($path.'/{tool}/{id}/file', [PageToolsController::class, 'file'])
            ->whereIn('tool', ['pages', 'photo'])->middleware('throttle:'.self::POLL_LIMITER)->name($name.'.file');
    }
}
