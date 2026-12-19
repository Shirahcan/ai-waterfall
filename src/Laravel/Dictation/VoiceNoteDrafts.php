<?php

namespace Shirahcan\AiClient\Laravel\Dictation;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A voice note recorded INTO a text box when live dictation is used up (1.90, self-hosted-stt 03a/04c).
 *
 * The person records, the words arrive a little later and land in their box, unsent: exactly what dictation
 * would have done, only not live. Nothing here is a message; a product's voice-note MESSAGES keep their own
 * storage and use {@see TranscribeAudioJob} with their own {@see ReceivesTranscript}.
 *
 * ⚠ SHORT-LIVED BY DESIGN. The audio is a private local file deleted the moment its words arrive (or fail); the
 * draft is a cache entry gone in an hour. Only its owner can read it.
 */
class VoiceNoteDrafts implements ReceivesTranscript
{
    public const DIR = 'ai-voice-notes';

    public const TTL_MINUTES = 60;

    public static function task(string $surface): string
    {
        return mb_substr(str_replace('.dictation.', '.voice_note.', DictationTranscriber::task($surface)), 0, 64);
    }

    public function create(Authenticatable $user, UploadedFile $audio, string $surface, ?string $language = null): string
    {
        $this->pruneStale();

        $id = (string) Str::uuid();
        $ext = strtolower($audio->getClientOriginalExtension() ?: $audio->extension() ?: 'webm');
        $ext = preg_match('/^[a-z0-9]{2,5}$/', $ext) === 1 ? $ext : 'webm';
        $path = self::DIR.'/'.$id.'.'.$ext;
        Storage::disk('local')->put($path, (string) file_get_contents($audio->getRealPath()));

        $this->put($id, [
            'user' => (string) $user->getAuthIdentifier(),
            'status' => 'transcribing',
            'text' => null,
            'language' => $language,
            'seconds' => null,
            'path' => $path,
        ]);

        try {
            TranscribeAudioJob::dispatch(static::class, $id, self::task($surface), $language);
        } catch (\Throwable $e) {
            // A sync queue runs the job here and rethrows its failure, after failed() has marked the draft. The note
            // was kept; the person sees "failed" on the next read rather than an upload error.
            report($e);
        }

        return $id;
    }

    /** @return array{id: string, status: string, text: ?string, language: ?string, seconds: ?int}|null */
    public function find(Authenticatable $user, string $id): ?array
    {
        $draft = Cache::get($this->key($id));
        if (! is_array($draft) || $draft['user'] !== (string) $user->getAuthIdentifier()) {
            return null;
        }

        return ['id' => $id, 'status' => $draft['status'], 'text' => $draft['text'], 'language' => $draft['language'], 'seconds' => $draft['seconds']];
    }

    public function audioFor(string $ref): ?array
    {
        $draft = Cache::get($this->key($ref));
        if (! is_array($draft) || ! Storage::disk('local')->exists($draft['path'])) {
            return null;
        }

        return ['bytes' => (string) Storage::disk('local')->get($draft['path']), 'filename' => basename($draft['path'])];
    }

    public function receiveTranscript(string $ref, array $result): void
    {
        $this->finish($ref, [
            'status' => 'ready',
            'text' => trim((string) ($result['text'] ?? '')),
            'language' => $result['language'] ?? null,
            'seconds' => isset($result['duration_seconds']) ? (int) round((float) $result['duration_seconds']) : null,
        ]);
    }

    public function transcriptFailed(string $ref, string $reason): void
    {
        $this->finish($ref, ['status' => 'failed']);
    }

    private function finish(string $ref, array $changes): void
    {
        $draft = Cache::get($this->key($ref));
        if (! is_array($draft)) {
            return;
        }
        Storage::disk('local')->delete($draft['path']);
        $this->put($ref, array_merge($draft, $changes));
    }

    private function put(string $id, array $draft): void
    {
        Cache::put($this->key($id), $draft, now()->addMinutes(self::TTL_MINUTES));
    }

    private function key(string $id): string
    {
        return 'ai-voice-note:'.$id;
    }

    /** A note whose job never ran (a stopped queue) must not keep a person's voice on disk past a day. */
    private function pruneStale(): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->files(self::DIR) as $file) {
            if ($disk->lastModified($file) < now()->subDay()->getTimestamp()) {
                $disk->delete($file);
            }
        }
    }
}
