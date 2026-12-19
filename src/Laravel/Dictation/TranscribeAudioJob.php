<?php

namespace Shirahcan\AiClient\Laravel\Dictation;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Shirahcan\AiClient\AiClient;
use Throwable;

/**
 * A recording's words on the BATCH lane, in the background (1.90, self-hosted-stt 03a).
 *
 * The batch lane tries the service's own Whisper first (free, no quota), then its cloud keys, so a note still
 * lands when the box's server is down. Three tries over ~20 minutes ride out a busy box or a provider blip; after
 * that the receiver is told, and shows the recording without words.
 *
 * WHICH AI JUSTIFICATION: a user acted (they recorded or uploaded it). Never dispatched on a timer.
 */
class TranscribeAudioJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** The service may wait up to 15 minutes on a small box; the worker must outlast it. */
    public int $timeout = 960;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    /**
     * @param  class-string<ReceivesTranscript>  $receiver
     * @param  string  $task  the usage ledger's task, e.g. "portify.voice_note.messaging"
     */
    public function __construct(
        public string $receiver,
        public string $ref,
        public string $task,
        public ?string $language = null,
    ) {
        $queue = config('ai-client.dictation.voice_notes.queue');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    public function handle(AiClient $ai): void
    {
        $receiver = $this->receiverInstance();
        $audio = $receiver->audioFor($this->ref);
        if ($audio === null) {
            return;
        }

        $result = $ai->transcribe($audio['bytes'], $audio['filename'], $this->task, $this->language, null, AiClient::LANE_BATCH);
        $receiver->receiveTranscript($this->ref, $result);
    }

    public function failed(?Throwable $e): void
    {
        try {
            $this->receiverInstance()->transcriptFailed($this->ref, $e?->getMessage() ?? 'transcription failed');
        } catch (Throwable $inner) {
            report($inner);
        }
    }

    private function receiverInstance(): ReceivesTranscript
    {
        $receiver = app($this->receiver);
        if (! $receiver instanceof ReceivesTranscript) {
            throw new \LogicException($this->receiver.' does not implement ReceivesTranscript');
        }

        return $receiver;
    }
}
