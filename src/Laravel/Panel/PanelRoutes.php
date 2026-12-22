<?php

namespace Shirahcan\AiClient\Laravel\Panel;

use Illuminate\Support\Facades\Route;

/**
 * The panel state's routes, mounted by the product INSIDE its signed-in API group:
 *
 *   Route::middleware('auth:...')->group(fn () => PanelRoutes::mount());   // GET + PUT ai/panel-state
 *
 * The table is published on request (`vendor:publish --tag=ai-client-panel`). The frontend is ai-ui's
 * `usePanelOpen` with a `sync` whose load / save call these and whose subscribe listens for
 * `ai-client.panel.event` on `ai-client.panel.channel`. Guests never reach it: they keep the per-device state.
 */
final class PanelRoutes
{
    public static function mount(string $path = 'ai/panel-state'): void
    {
        $path = trim($path, '/');
        Route::get($path, [PanelStateController::class, 'show'])->name('ai.panel-state.show');
        Route::put($path, [PanelStateController::class, 'update'])->name('ai.panel-state.update');
    }
}
