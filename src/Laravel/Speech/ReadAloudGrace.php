<?php

namespace Shirahcan\AiClient\Laravel\Speech;

/**
 * How long the chat panel waits for the studio voice's first clip before the browser reads the answer instead
 * (1.93, owner 2026-12-20: "on the test box the grace should be 15s").
 *
 * Optional, beside {@see ReadAloudSettings}: a product's settings class implements it to set the wait per box
 * (a smaller box needs longer). Without it, the voices route sends no wait and the panel keeps its own default.
 */
interface ReadAloudGrace
{
    /** Seconds to wait for the first clip, at least 1. */
    public function firstClipWaitSeconds(): int;
}
