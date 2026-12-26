<?php

namespace Shirahcan\AiClient\Laravel\TranslationPacks;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\Exceptions\AiPausedException;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;
use Throwable;

/**
 * Our draft for the translator to correct, in Word (1.127.0), then the email to them. The AI call was asked for: somebody
 * pressed "Send to the translator". ⚠ The draft is a help, never a condition: with none, they are asked all the same.
 */
final class PrepareTranslationPackJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const POLL_SECONDS = 15;

    /** About ten minutes of waiting for a long document. */
    public int $tries = 40;

    public int $timeout = 180;

    public function __construct(public readonly string $packId)
    {
        $queue = config('ai-client.translation_packs.queue');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    public function handle(AiClient $client, PackFiles $files, TranslationPacks $packs): void
    {
        $pack = TranslationPack::query()->find($this->packId);
        if ($pack === null || $pack->status !== TranslationPack::PREPARING) {
            return;
        }
        $draft = null;
        try {
            $run = $pack->draft_id !== null ? $client->documents()->translationStatus($pack->draft_id)
                : $client->documents()->translate((string) $files->read($pack->file('original')), $pack->file('original')['name'], $pack->to_language, $pack->from_language);
            if ($run->isPending() && $this->attempts() < $this->tries) {
                $pack->update(['draft_id' => $run->id]);
                $this->release(self::POLL_SECONDS);

                return;
            }
            $draft = $run->isReady() ? $this->inWord($client, $files, $pack, $run->id) : null;
        } catch (AiPausedException|AiRequestRefusedException $e) {
            report($e); // the file, or a pause: trying again changes nothing
        } catch (Throwable $e) {
            if ($this->attempts() < 4) {
                throw $e;
            }
            report($e);
        }
        $packs->prepared($pack, $draft);
    }

    public function backoff(): int
    {
        return 30;
    }

    /** Never leave a translator nobody told: the last failure still sends it, without a draft. */
    public function failed(?Throwable $e): void
    {
        $pack = TranslationPack::query()->find($this->packId);
        if ($pack?->status === TranslationPack::PREPARING) {
            app(TranslationPacks::class)->prepared($pack, null);
        }
    }

    /** @return array{ref: string, name: string, mime: string} */
    private function inWord(AiClient $client, PackFiles $files, TranslationPack $pack, string $id): array
    {
        $made = $client->documents()->translationFile($id);
        $name = 'DRAFT to correct - '.$pack->title;
        try {
            $bytes = str_starts_with($made['bytes'], '%PDF-') ? $client->documents()->asWord($made['bytes']) : $made['bytes'];
        } catch (AiRequestRefusedException $e) {
            report($e);

            return $files->keep($made['bytes'], $name.'.pdf', 'application/pdf'); // still worth reading beside the original
        }

        return $files->keep($bytes, $name.'.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    }
}
