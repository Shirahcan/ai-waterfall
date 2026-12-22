<?php

namespace Shirahcan\AiClient\Laravel\Panel;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * A person opened or closed their assistant panel: pushed to their own private channel so every other session they
 * have open follows (1.104.0). Sent at once, not queued: a panel that follows a minute later reads as a bug.
 *
 * The channel and event names are the product's (`ai-client.panel.channel`, `ai-client.panel.event`), because each
 * product already authorises a per-person channel of its own (Portify: `user.{id}`).
 */
class PanelStateChanged implements ShouldBroadcastNow
{
    public function __construct(
        public readonly string $userRef,
        public readonly bool $open,
        public readonly ?string $origin,
        public readonly string $updatedAt,
    ) {}

    public function broadcastOn(): array
    {
        $pattern = (string) config('ai-client.panel.channel', 'user.{id}');

        return [new PrivateChannel(str_replace('{id}', $this->userRef, $pattern))];
    }

    public function broadcastAs(): string
    {
        return (string) config('ai-client.panel.event', 'ai.panel.state');
    }

    /** @return array{open: bool, origin: ?string, updated_at: string} */
    public function broadcastWith(): array
    {
        return ['open' => $this->open, 'origin' => $this->origin, 'updated_at' => $this->updatedAt];
    }
}
