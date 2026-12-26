<?php

namespace Shirahcan\AiClient\Laravel\TranslationPacks;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\Laravel\Fillable\DigitalSeal;

/**
 * The translation, the affidavit, the signed declaration and the original as one PDF, in that order (1.127.0). No AI.
 * ⚠ A failure leaves the pack JOINING with everything kept; dispatching this again is always safe.
 */
final class JoinTranslationPackJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 8;

    public int $timeout = 300;

    public function __construct(public readonly string $packId)
    {
        $queue = config('ai-client.translation_packs.queue');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    /** @return list<int> an ai-service restart is over in a minute; a longer fault gets an hour or two */
    public function backoff(): array
    {
        return [30, 120, 600, 1800, 3600];
    }

    public function handle(AiClient $client, PackFiles $files, TranslationPacks $packs, DigitalSeal $seal): void
    {
        $pack = TranslationPack::query()->find($this->packId);
        if ($pack === null || $pack->status !== TranslationPack::JOINING) {
            return;
        }
        $filled = $client->documents()->fillPlaces($this->read($files, $pack, 'statement'), TranslationPacks::sheet($pack)->items(), $this->record($pack));
        $sent = [];
        foreach (['translation' => 'Translation', 'affidavit' => 'Affidavit', 'declaration' => "Translator's declaration", 'pages' => 'Original document'] as $which => $called) {
            if ($which === 'declaration') {
                $sent[] = ['name' => $called, 'bytes' => $filled->pdf];
            } elseif ($pack->file($which) !== null) {
                $sent[] = ['name' => $called, 'bytes' => $this->read($files, $pack, $which)];
            }
        }
        // Sealed as one, last: a seal on a part would not outlive being joined.
        [$whole] = $seal->onto($client->documents()->whole($sent), "Translation of {$pack->title}");
        $packs->joined($pack, $whole->pdf);
    }

    private function read(PackFiles $files, TranslationPack $pack, string $which): string
    {
        return $files->read($pack->file($which)) ?? throw new RuntimeException("The {$which} of translation pack {$this->packId} is missing.");
    }

    /** @return array<string, mixed> the page after the declaration: who signed it, and how it was known to be them */
    private function record(TranslationPack $pack): array
    {
        $signed = collect($pack->events)->where('what', 'signed')->last() ?? [];
        $rows = [['Name', $pack->translator_name], ['Email', $pack->translator_email], ['Signed (UTC)', str_replace('T', ' ', substr((string) ($signed['at'] ?? ''), 0, 19))],
            ['Agreed to', (string) ($signed['agreed_to'] ?? '')], ['Identity', 'Link and one-time code sent to that email address'],
            ['Network address', (string) ($signed['ip'] ?? '')]];

        return ['title' => 'Signing record', 'intro' => 'This page was added when the translator signed the declaration.', 'sections' => [
            ['heading' => 'Document', 'rows' => [['Title', $pack->title], ['Reference', (string) $pack->getKey()]]],
            ['heading' => 'Translator', 'rows' => array_values(array_filter($rows, fn ($r) => $r[1] !== ''))],
        ]];
    }
}
