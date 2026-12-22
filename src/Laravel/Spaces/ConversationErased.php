<?php

namespace Shirahcan\AiClient\Laravel\Spaces;

/**
 * A person erased one of their conversations from the panel, and ai-service confirmed it (1.105.0).
 *
 * ai-service only holds the words. Whatever the PRODUCT keeps for that conversation (the files sent into it, its own
 * row, a pointer to reopen it) is the product's to remove, and until this event nothing told it: Portify kept the
 * uploaded files until their retention ran out (found 2026-12-22). Listen for this and remove them.
 *
 * `$conversationId` is ai-service's thread id. It was in this person's space, so a product may act on it.
 */
final class ConversationErased
{
    public function __construct(
        public readonly string $spaceId,
        public readonly string $conversationId,
    ) {}
}
