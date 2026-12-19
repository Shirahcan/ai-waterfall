<?php

namespace Shirahcan\AiClient\Laravel\Dictation;

/** The fallback: config `ai-client.dictation.voice_notes.*`. A product with DB-backed gates binds its own. */
final class ConfigVoiceNoteSettings implements VoiceNoteSettings
{
    public function voiceNotesEnabled(): bool
    {
        return (bool) config('ai-client.dictation.voice_notes.enabled', false);
    }

    public function voiceNoteMaxSeconds(): int
    {
        return max(10, (int) config('ai-client.dictation.voice_notes.max_seconds', 300));
    }
}
