<?php

namespace Shirahcan\AiClient\Laravel\Speech;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * An answer being read aloud in the studio voice (1.91, Portify plan self-hosted-stt 04d).
 *
 * Owner 2026-12-19: "The entirety of what Porter still speak should be sent to a background job for processing, which
 * 'streams' back the audio that is being polled on." So a reading is ONE queued job for the whole answer
 * ({@see MakeReadingJob}): it makes the sentences' clips in order and keeps each the moment it is made; the browser
 * polls and plays clip N as soon as it exists. No voice is made inside a request.
 *
 * ⚠ SHORT-LIVED BY DESIGN. Clips are private local files, the reading a cache entry; both are gone within the hour,
 * and only the person who asked can read them. Stop deletes them at once.
 */
class Readings
{
    public const DIR = 'ai-readings';

    public const TTL_MINUTES = 30;

    /** An answer is read, not a document: longer text is cut here, and the browser reads it all in its own voice. */
    public const MAX_CHARS = 4000;

    public const MAX_SENTENCE = 240;

    /** @return array{id: string, sentences: list<string>} */
    public function create(Authenticatable $user, string $text, ?string $language = null, ?string $voice = null): array
    {
        $this->pruneStale();
        $id = (string) Str::uuid();
        $sentences = self::sentencesFor(mb_substr($text, 0, self::MAX_CHARS));
        Cache::put($this->key($id), [
            'user' => (string) $user->getAuthIdentifier(),
            'status' => 'making',
            'sentences' => $sentences,
            'language' => $language,
            // 1.92: the voice the person picked; null = the assistant's own (read when the job runs).
            'voice' => $voice,
            'ready' => [],
            'failed' => [],
        ], now()->addMinutes(self::TTL_MINUTES));

        try {
            MakeReadingJob::dispatch($id);
        } catch (\Throwable $e) {
            // A sync queue runs the job here; its failure is on the reading, and the browser voice reads it.
            report($e);
        }

        return ['id' => $id, 'sentences' => $sentences];
    }

    /** @return array{id: string, status: string, sentences: list<string>, ready: list<int>, failed: list<int>}|null */
    public function find(Authenticatable $user, string $id): ?array
    {
        $reading = $this->read($id);
        if ($reading === null || $reading['user'] !== (string) $user->getAuthIdentifier()) {
            return null;
        }

        return [
            'id' => $id,
            'status' => $this->stopped($id) ? 'stopped' : $reading['status'],
            'sentences' => $reading['sentences'],
            'ready' => array_values($reading['ready']),
            'failed' => array_values($reading['failed']),
        ];
    }

    /** The clip's bytes, for its owner, once it is made. */
    public function clip(Authenticatable $user, string $id, int $index): ?string
    {
        $reading = $this->find($user, $id);
        if ($reading === null || ! in_array($index, $reading['ready'], true)) {
            return null;
        }
        $path = $this->clipPath($id, $index);

        return Storage::disk('local')->exists($path) ? (string) Storage::disk('local')->get($path) : null;
    }

    /** Stop: the job checks between sentences and makes no more; the clips go now. */
    public function stop(Authenticatable $user, string $id): bool
    {
        if ($this->find($user, $id) === null) {
            return false;
        }
        Cache::put($this->key($id).':stop', true, now()->addMinutes(self::TTL_MINUTES));
        Storage::disk('local')->deleteDirectory(self::DIR.'/'.$id);

        return true;
    }

    // --- The job's side ---------------------------------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function read(string $id): ?array
    {
        $reading = Cache::get($this->key($id));

        return is_array($reading) ? $reading : null;
    }

    public function stopped(string $id): bool
    {
        return Cache::get($this->key($id).':stop') === true;
    }

    public function keepClip(string $id, int $index, string $audio): void
    {
        if ($this->stopped($id)) {
            return;
        }
        Storage::disk('local')->put($this->clipPath($id, $index), $audio);
        $this->change($id, fn (array $r) => array_merge($r, ['ready' => array_values(array_unique([...$r['ready'], $index]))]));
    }

    public function clipFailed(string $id, int $index): void
    {
        $this->change($id, fn (array $r) => array_merge($r, ['failed' => array_values(array_unique([...$r['failed'], $index]))]));
    }

    public function finish(string $id, string $status): void
    {
        $this->change($id, fn (array $r) => array_merge($r, ['status' => $status]));
        if ($this->stopped($id)) {
            Storage::disk('local')->deleteDirectory(self::DIR.'/'.$id);
        }
    }

    /**
     * Sentences of at most ~240 characters, so the first clip is quick and none is too long for a voice server. The
     * browser reads the SAME list when it falls back, so both voices read the same words.
     *
     * @return list<string>
     */
    public static function sentencesFor(string $text): array
    {
        // A line break ends a sentence; one already ending in . ! ? keeps its own mark (never "15th!.").
        $flat = preg_replace(['/([^.!?\s])[ \t]*\n+/u', '/\s*\n+/u'], ['$1. ', ' '], $text) ?? $text;
        preg_match_all('/[^.!?]+[.!?]*["\')\]]*\s*/u', $flat, $m);
        $rough = $m[0] !== [] ? $m[0] : [$flat];
        $out = [];
        foreach ($rough as $piece) {
            $piece = trim($piece);
            if (preg_replace('/[.!?,;:\s]/u', '', $piece) === '') {
                continue;
            }
            // A long sentence breaks at commas, then at spaces.
            while (mb_strlen($piece) > self::MAX_SENTENCE) {
                $head = mb_substr($piece, 0, self::MAX_SENTENCE + 1);
                $cut = max((int) mb_strrpos($head, ', '), (int) mb_strrpos($head, ' '));
                $at = $cut > 40 ? $cut + 1 : self::MAX_SENTENCE;
                $out[] = trim(mb_substr($piece, 0, $at));
                $piece = trim(mb_substr($piece, $at));
            }
            if ($piece !== '') {
                $out[] = $piece;
            }
        }

        return $out;
    }

    private function change(string $id, callable $fn): void
    {
        // Only the job writes ready/failed/status, one sentence at a time, so a lock is not needed; Stop has its own key.
        $reading = $this->read($id);
        if ($reading !== null) {
            Cache::put($this->key($id), $fn($reading), now()->addMinutes(self::TTL_MINUTES));
        }
    }

    private function clipPath(string $id, int $index): string
    {
        return self::DIR.'/'.$id.'/'.$index.'.mp3';
    }

    private function key(string $id): string
    {
        return 'ai-reading:'.$id;
    }

    /** A reading whose job never ran (a stopped queue) must not keep clips on disk past an hour. */
    private function pruneStale(): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->directories(self::DIR) as $dir) {
            $files = $disk->files($dir);
            $newest = $files === [] ? 0 : max(array_map(fn ($f) => $disk->lastModified($f), $files));
            if ($newest < now()->subHour()->getTimestamp()) {
                $disk->deleteDirectory($dir);
            }
        }
    }
}
