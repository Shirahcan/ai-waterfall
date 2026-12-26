<?php

namespace Shirahcan\AiClient\Laravel\TranslationPacks;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Every file of a pack, encrypted on the product's private disk (`ai-client.translation_packs.disk`, else its default). */
class PackFiles
{
    private const FOLDER = 'translation-packs';

    /** @return array{ref: string, name: string, mime: string} */
    public function keep(string $bytes, string $name, string $mime): array
    {
        $ref = self::FOLDER.'/'.now()->format('Y/m').'/'.Str::uuid().'.enc';
        if (! $this->disk()->put($ref, Crypt::encryptString($bytes))) {
            throw new RuntimeException('A file of a translation pack could not be stored.');
        }

        return ['ref' => $ref, 'name' => mb_substr($name, 0, 200), 'mime' => $mime];
    }

    /** @param  ?array{ref: string}  $file */
    public function read(?array $file): ?string
    {
        $ref = (string) ($file['ref'] ?? '');
        $kept = $this->ours($ref) ? $this->disk()->get($ref) : null;
        try {
            return $kept === null ? null : Crypt::decryptString($kept);
        } catch (DecryptException $e) {
            report($e);

            return null;
        }
    }

    /** @param  ?array{ref: string}  $file */
    public function forget(?array $file): void
    {
        if ($this->ours((string) ($file['ref'] ?? ''))) {
            $this->disk()->delete($file['ref']);
        }
    }

    private function ours(string $ref): bool
    {
        return str_starts_with($ref, self::FOLDER.'/') && ! str_contains($ref, '..');
    }

    private function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk(config('ai-client.translation_packs.disk') ?: null);
    }
}
