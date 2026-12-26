<?php

namespace Shirahcan\AiClient\Laravel\Documents;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\DocumentComparison;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Two files compared for one person (1.119.0; plan shared-document-tools-2-2026-12-26, 05). No table. Two files the
 * person brings: mount {@see CompareRoutes} and write nothing. Two files the product holds, one route of yours:
 *
 *   abort_unless($mayOpenBoth, 403);
 *   return ComparisonsController::answer(fn () => $comparisons->start($user, $before, $after, about: ['case' => $case->id]), 202);
 *
 * ⚠ YOU CHECK BOTH FILES BEFORE start(). The `id` handed out is sealed: it holds who asked, so nobody else can use it,
 * and what you put in `about`. It lives seven days, longer than some permissions: with allowWhile() you are asked again
 * at every look. ai-service deletes the files and what was found after seven days; then state() is a 404.
 */
class Comparisons
{
    public const SIDES = ['before', 'after'];

    /** @var (Closure(Authenticatable, array<string, string|int>): bool)|null */
    private static ?Closure $allowed = null;

    public function __construct(private readonly AiClient $client) {}

    /**
     * May this person still see a comparison about this? Asked at every look at one that was started with `about`, and
     * never for two files a person brought themselves. Set it once, in a service provider.
     *
     * @param  (Closure(Authenticatable, array<string, string|int>): bool)|null  $ask
     */
    public static function allowWhile(?Closure $ask): void
    {
        self::$allowed = $ask;
    }

    /**
     * @param  array{bytes: string, name: string}  $before  the earlier version
     * @param  array{bytes: string, name: string}  $after
     * @param  array<string, string|int>  $about  what these files belong to, for allowWhile()
     * @return array{id: string, status: string, step: int, steps: int, error: ?string, names: array{before: string, after: string}, comparison: ?array<string, mixed>}
     */
    public function start(Authenticatable $reader, array $before, array $after, array $about = [], string $language = 'English'): array
    {
        $run = $this->client->documents()->compare($before['bytes'], $before['name'], $after['bytes'], $after['name'], $language);
        // Short enough that the sealed id still fits in an address.
        $names = ['before' => mb_substr($before['name'], 0, 120), 'after' => mb_substr($after['name'], 0, 120)];
        $sealed = Crypt::encryptString((string) json_encode(['run' => $run->id, 'reader' => self::who($reader), 'names' => $names, 'about' => $about], JSON_UNESCAPED_UNICODE));

        return $this->told(self::inAnAddress($sealed), $run, $names);
    }

    /** @return array{id: string, status: string, step: int, steps: int, error: ?string, names: array{before: string, after: string}, comparison: ?array<string, mixed>} */
    public function state(Authenticatable $reader, string $id): array
    {
        $open = $this->open($reader, $id);

        return $this->told($id, $this->kept(fn () => $this->client->documents()->comparisonStatus($open['run'])), $open['names']);
    }

    /** The PDF the marks are drawn on. */
    public function file(Authenticatable $reader, string $id, string $side): string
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

    /** @return array{run: string, names: array{before: string, after: string}, about: array<string, string|int>} */
    private function open(Authenticatable $reader, string $id): array
    {
        try {
            $held = json_decode(Crypt::decryptString(strtr($id, '-_', '+/')), true);
        } catch (DecryptException) {
            $held = null;
        }
        if (! is_array($held) || ! isset($held['run'], $held['reader'], $held['names'], $held['about']) || ! hash_equals((string) $held['reader'], self::who($reader))
            || ($held['about'] !== [] && self::$allowed !== null && ! (self::$allowed)($reader, $held['about']))) {
            throw new NotFoundHttpException('This comparison is not here.');
        }

        return $held;
    }

    /** The class too: a client 7 and an admin 7 are two people where a product keeps them in two tables. */
    private static function who(Authenticatable $reader): string
    {
        return $reader::class.':'.$reader->getAuthIdentifier();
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
