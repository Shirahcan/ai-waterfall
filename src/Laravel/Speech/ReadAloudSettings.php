<?php

namespace Shirahcan\AiClient\Laravel\Speech;

/**
 * Whether an assistant's answers may be read aloud in the studio voice, and in which voice (1.91, Portify plan
 * self-hosted-stt 04d).
 *
 * The kit binds {@see ConfigReadAloudSettings}; a product with DB-backed gates binds its own:
 *
 *   $this->app->singleton(ReadAloudSettings::class, MyReadAloudSettings::class);
 */
interface ReadAloudSettings
{
    /** Off, the reading routes answer 404 and the browser reads aloud in its own voice. */
    public function readAloudEnabled(): bool;

    /** The stored voice the answer is read in (an ai-service voice profile), or null when none is set: off. */
    public function readAloudVoice(): ?string;

    /** The usage ledger's task for a reading, e.g. "portify.read_aloud". */
    public function readAloudTask(): string;
}
