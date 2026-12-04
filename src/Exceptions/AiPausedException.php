<?php

namespace Shirahcan\AiClient\Exceptions;

/**
 * The product paused paid AI for this request (2026-12-04: a test session, a demo, or a guest watching one), so nothing
 * was sent. An AiUnavailableException on purpose: every caller already degrades to its deterministic path for that,
 * so a paused call costs nothing and breaks nothing.
 */
class AiPausedException extends AiUnavailableException
{
    public function __construct(private readonly string $reason)
    {
        parent::__construct('AI is paused here: '.$reason);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
