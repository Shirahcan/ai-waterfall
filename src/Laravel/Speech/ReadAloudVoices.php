<?php

namespace Shirahcan\AiClient\Laravel\Speech;

use Illuminate\Support\Facades\Cache;
use Shirahcan\AiClient\AiClient;
use Throwable;

/**
 * The voices a person may pick for read aloud (1.92, Portify plan assistant-voices 02, owner 2026-12-19: "each
 * assistant has a default that can be overriden").
 *
 * Every ENABLED voice profile in ai-service, with what it sounds like, cached for 5 minutes. A legacy raw voice is never
 * offered (it is spoken by one provider only, so a fallback would change speaker). ai-service unreachable = only the
 * default is offered, said in the log, never an error to the reader.
 *
 * @phpstan-type Voice array{id: string, label: string, gender: ?string, accent: ?string, language: ?string, description: ?string}
 */
final class ReadAloudVoices
{
    public const CACHE_KEY = 'ai-read-aloud:voices';

    public const CACHE_SECONDS = 300;

    public function __construct(private readonly AiClient $ai) {}

    /** @return list<Voice> */
    public function all(): array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $listed = $this->ai->speechVoices()['voices'];
        } catch (Throwable $e) {
            report($e);

            return [];
        }
        $voices = [];
        foreach ($listed as $v) {
            if (($v['kind'] ?? null) !== 'profile' || ($v['id'] ?? '') === '') {
                continue;
            }
            $voices[] = [
                'id' => (string) $v['id'],
                'label' => (string) ($v['label'] ?? $v['id']),
                'gender' => $v['gender'] ?? null,
                'accent' => $v['accent'] ?? null,
                'language' => $v['language'] ?? null,
                'description' => $v['description'] ?? null,
            ];
        }
        Cache::put(self::CACHE_KEY, $voices, self::CACHE_SECONDS);

        return $voices;
    }

    /** Whether a person may ask for this voice: one of the offered voices, or the default itself. */
    public function allows(string $voice, ?string $default): bool
    {
        if ($voice === $default) {
            return true;
        }
        foreach ($this->all() as $v) {
            if ($v['id'] === $voice) {
                return true;
            }
        }

        return false;
    }
}
