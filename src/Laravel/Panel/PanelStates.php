<?php

namespace Shirahcan\AiClient\Laravel\Panel;

use Illuminate\Support\Facades\DB;

/**
 * Whether a person's assistant panel is open, kept on their ACCOUNT (1.104.0).
 *
 * Owner 2026-12-22: "the opened state of the chat panel should be linked/persisted to user's account and not just the
 * browser/device so switching accounts and impersonations don't retain the state for another account; guests still
 * use the per-device state; generally, chat panel changes should sync via web pushes, so they're synced across the
 * user's sessions". Every product keeps it in THIS table (published into its own database), written by THIS code, and
 * each change is pushed to the person's other sessions ({@see PanelStateChanged}).
 *
 * ⚠ NO ROW MEANS "NEVER CHOSEN", which the panel reads as closed. The key is the signed-in account the product
 * serves (under impersonation, the person being viewed as), never a device.
 */
class PanelStates
{
    public const TABLE = 'ai_panel_states';

    /** @return array{open: bool, updated_at: ?string} */
    public function for(string $userRef): array
    {
        $row = DB::table(self::TABLE)->where('user_ref', $userRef)->first();

        return [
            'open' => (bool) ($row->open ?? false),
            'updated_at' => $row?->updated_at !== null ? (string) $row->updated_at : null,
        ];
    }

    /**
     * Keep the choice and push it to the person's other sessions. `origin` is the session that made it, so that one
     * session can ignore its own echo. A push that fails (no socket server) never fails the write.
     *
     * @return array{open: bool, updated_at: ?string}
     */
    public function set(string $userRef, bool $open, ?string $origin = null): array
    {
        $now = now();
        DB::table(self::TABLE)->updateOrInsert(['user_ref' => $userRef], ['open' => $open, 'updated_at' => $now]);
        $state = ['open' => $open, 'updated_at' => (string) $now];

        try {
            event(new PanelStateChanged($userRef, $open, $origin, (string) $now));
        } catch (\Throwable $e) {
            report($e);
        }

        return $state;
    }
}
