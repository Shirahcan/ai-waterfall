<?php

namespace Shirahcan\AiClient\Laravel\Documents;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\DocumentComparison;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Compare two files a reader may already open (1.115.0; plan shared-document-tools-2-2026-12-26, 05). Pairs with ai-ui's
 * `CompareView`: three routes, and no table.
 *
 *   POST  $comparisons->start($readerId, $before, $after, about: ['case' => $case->id])   -> {id, status, ...}
 *   GET   $comparisons->state($readerId, $id)                                             -> the same, until ready
 *   GET   $comparisons->file($readerId, $id, 'before'|'after')                            -> PDF bytes
 *
 * ⚠ THE PRODUCT CHECKS BOTH FILES BEFORE start(). The `id` handed out is sealed: it holds who asked, so nobody else can
 * use it, and what you put in `about`, so you can check again that they may still see it (about()).
 * ai-service deletes the files and what was found after seven days; then state() is a 404.
 */
class Comparisons
{
    public const SIDES = ['before', 'after'];

    public function __construct(private readonly AiClient $client) {}

    /**
     * @param  array{bytes: string, name: string}  $before  the earlier version
     * @param  array{bytes: string, name: string}  $after
     * @param  array<string, string|int>  $about  what these files are, for your own check later
     * @return array<string, mixed>
     */
    public function start(string $reader, array $before, array $after, array $about = [], string $language = 'English'): array
    {
        $run = $this->client->documents()->compare($before['bytes'], $before['name'], $after['bytes'], $after['name'], $language);
        // Short enough that the sealed id still fits in an address.
        $names = ['before' => mb_substr($before['name'], 0, 120), 'after' => mb_substr($after['name'], 0, 120)];
        $sealed = Crypt::encryptString((string) json_encode(['run' => $run->id, 'reader' => $reader, 'names' => $names, 'about' => $about], JSON_UNESCAPED_UNICODE));

        return $this->told(self::inAnAddress($sealed), $run, $names);
    }

    /** @return array{id: string, status: string, step: int, steps: int, error: ?string, names: array{before: string, after: string}, comparison: ?array<string, mixed>} */
    public function state(string $reader, string $id): array
    {
        $open = $this->open($reader, $id);

        return $this->told($id, $this->kept(fn () => $this->client->documents()->comparisonStatus($open['run'])), $open['names']);
    }

    public function file(string $reader, string $id, string $side): string
    {
        $open = $this->open($reader, $id);
        if (! in_array($side, self::SIDES, true)) {
            throw new NotFoundHttpException('There is no such side of this comparison.');
        }

        return $this->kept(fn () => $this->client->documents()->comparisonFile($open['run'], $side))['bytes'];
    }

    /** Deleted after its seven days: said as that, not as a fault. */
    private function kept(callable $ask): mixed
    {
        try {
            return $ask();
        } catch (AiRequestRefusedException $e) {
            throw $e->status === 404 ? new NotFoundHttpException('This comparison is no longer kept. Compare the two files again.', $e) : $e;
        }
    }

    /** What you passed to start(). @return array<string, string|int> */
    public function about(string $reader, string $id): array
    {
        return $this->open($reader, $id)['about'];
    }

    /** @return array{run: string, names: array{before: string, after: string}, about: array<string, string|int>} */
    private function open(string $reader, string $id): array
    {
        try {
            $held = json_decode(Crypt::decryptString(strtr($id, '-_', '+/')), true);
        } catch (DecryptException) {
            $held = null;
        }
        if (! is_array($held) || ! isset($held['run'], $held['reader']) || ! hash_equals((string) $held['reader'], $reader)) {
            throw new NotFoundHttpException('This comparison is not here.');
        }

        return $held;
    }

    private function told(string $id, DocumentComparison $run, array $names): array
    {
        return ['id' => $id, 'status' => $run->status, 'step' => (int) ($run->metadata['steps_done'] ?? 0), 'steps' => (int) ($run->metadata['steps'] ?? 0),
            'error' => $run->error, 'names' => $names, 'comparison' => $run->isReady() ? $run->found : null];
    }

    /** Laravel's sealed text is base64: "/" and "+" would break an address. */
    private static function inAnAddress(string $sealed): string
    {
        return rtrim(strtr($sealed, '+/', '-_'), '=');
    }
}
