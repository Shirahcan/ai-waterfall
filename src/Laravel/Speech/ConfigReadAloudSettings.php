<?php

namespace Shirahcan\AiClient\Laravel\Speech;

/** The fallback: config `ai-client.read_aloud.*`. A product with DB-backed gates binds its own. */
final class ConfigReadAloudSettings implements ReadAloudSettings
{
    public function readAloudEnabled(): bool
    {
        return (bool) config('ai-client.read_aloud.enabled', false);
    }

    public function readAloudVoice(): ?string
    {
        $voice = config('ai-client.read_aloud.voice');

        return is_string($voice) && $voice !== '' ? $voice : null;
    }

    public function readAloudTask(): string
    {
        $task = config('ai-client.read_aloud.task');

        return is_string($task) && $task !== '' ? $task : 'read_aloud';
    }
}
