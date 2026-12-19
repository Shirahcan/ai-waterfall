<?php

namespace Shirahcan\AiClient\Laravel\Speech;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Shirahcan\AiClient\AiClient;
use Throwable;

/**
 * Makes one reading's clips, in order, keeping each the moment it is made (1.91, self-hosted-stt 04d).
 *
 * ONE job per answer, on its OWN queue (owner 2026-12-19: "use the dedicated queue and worker"), so a person who
 * pressed read aloud never waits behind other background work. It checks Stop between sentences. A sentence whose clip
 * fails is marked failed and the next is tried; the browser reads what has no clip.
 *
 * WHICH AI JUSTIFICATION: a user asked (pressed read aloud, or has hands-free on). Never dispatched on a timer.
 */
class MakeReadingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Once: a retry would start the answer again after the person has already heard it in the browser voice. */
    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public string $readingId)
    {
        $queue = config('ai-client.read_aloud.queue');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    public function handle(AiClient $ai, Readings $readings, ReadAloudSettings $settings): void
    {
        $reading = $readings->read($this->readingId);
        if ($reading === null) {
            return;
        }
        // 1.92: the person's pick, checked when the reading was made; else the assistant's own voice.
        $voice = is_string($reading['voice'] ?? null) && $reading['voice'] !== '' ? $reading['voice'] : $settings->readAloudVoice();
        if ($voice === null) {
            $readings->finish($this->readingId, 'failed');

            return;
        }
        foreach ($reading['sentences'] as $index => $sentence) {
            if ($readings->stopped($this->readingId)) {
                $readings->finish($this->readingId, 'stopped');

                return;
            }
            try {
                $clip = $ai->speak($sentence, $voice, $settings->readAloudTask());
                $readings->keepClip($this->readingId, $index, $clip['audio']);
            } catch (Throwable $e) {
                $readings->clipFailed($this->readingId, $index);
                report($e);
            }
        }
        $readings->finish($this->readingId, 'done');
    }

    public function failed(?Throwable $e): void
    {
        try {
            app(Readings::class)->finish($this->readingId, 'failed');
        } catch (Throwable $inner) {
            report($inner);
        }
    }
}
