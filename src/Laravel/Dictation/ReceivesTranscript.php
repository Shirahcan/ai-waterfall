<?php

namespace Shirahcan\AiClient\Laravel\Dictation;

/**
 * Whoever owns a recording and wants its words (1.90): a message's voice note, an intro video, a voice-note draft.
 *
 * {@see TranscribeAudioJob} holds only the receiver's class and a reference, never the audio: the bytes stay where
 * the product keeps them and are read when the job runs, so a queue payload never carries a person's voice.
 */
interface ReceivesTranscript
{
    /**
     * The recording's bytes and a filename (its extension tells the service the format), or null when it is gone
     * (deleted before the job ran): the job then stops quietly.
     *
     * @return array{bytes: string, filename: string}|null
     */
    public function audioFor(string $ref): ?array;

    /** @param  array{text: string, duration_seconds: ?float, language: ?string, provider: string, latency_ms: int}  $result */
    public function receiveTranscript(string $ref, array $result): void;

    /** Every attempt failed. Show the recording without words; never block what it belongs to. */
    public function transcriptFailed(string $ref, string $reason): void;
}
