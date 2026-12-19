<?php

namespace Shirahcan\AiClient\Laravel\Dictation;

/**
 * Whether a person may record a voice note when live dictation is used up, and how long one may be (1.90).
 *
 * Separate from {@see DictationSettings} so a product that binds its own dictation settings keeps working.
 * The kit binds {@see ConfigVoiceNoteSettings}; a product with DB-backed gates binds its own:
 *
 *   $this->app->singleton(VoiceNoteSettings::class, MyVoiceNoteSettings::class);
 */
interface VoiceNoteSettings
{
    /** Off, the voice-note routes answer 404 and the composer offers no voice note. */
    public function voiceNotesEnabled(): bool;

    /** The longest note accepted, in seconds. */
    public function voiceNoteMaxSeconds(): int;
}
