<?php

namespace Shirahcan\AiClient\Laravel\Dictation;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Shirahcan\AiClient\AiClient;
use Throwable;

/**
 * Live dictation's availability, and the voice note offered when it is used up (1.90, self-hosted-stt 03a).
 *
 *   GET  <prefix>/availability     {live_available, voice_note_available, reason, retry_at, seconds_left_today}
 *   POST <prefix>/voice-note       202 {id, status: transcribing}
 *   GET  <prefix>/voice-note/{id}  {id, status: transcribing|ready|failed, text, language, seconds}
 *
 * Same estate shape as dictation: {success, message, data}.
 */
final class VoiceNoteController extends Controller
{
    /** The service's answer is shared by everyone, so it is asked at most once a minute. */
    public const SERVICE_CACHE_SECONDS = 60;

    public function availability(Request $request, AiClient $ai, DictationSettings $dictation, VoiceNoteSettings $notes, DictationTranscriber $transcriber): JsonResponse
    {
        if (! $dictation->enabled()) {
            return $this->fail('Dictation is not available yet.', 404);
        }

        try {
            $service = Cache::remember('ai-dictation:availability', self::SERVICE_CACHE_SECONDS, fn () => $ai->transcriptionAvailability());
        } catch (Throwable $e) {
            report($e);
            $service = ['live_available' => false, 'batch_available' => false, 'retry_at' => null, 'reason' => 'unreachable'];
        }

        $left = $transcriber->secondsLeftToday($request->user());
        $live = $service['live_available'] && $left > 0;
        $reason = ! $service['live_available'] ? $service['reason'] : ($left <= 0 ? 'personal_minutes' : null);
        $retryAt = ! $service['live_available'] ? $service['retry_at'] : ($left <= 0 ? now()->addDay()->startOfDay()->toIso8601String() : null);

        return $this->ok([
            'live_available' => $live,
            'voice_note_available' => $notes->voiceNotesEnabled() && $service['batch_available'],
            'reason' => $live ? null : $reason,
            'retry_at' => $live ? null : $retryAt,
            'seconds_left_today' => $left,
            'voice_note_max_seconds' => $notes->voiceNoteMaxSeconds(),
        ]);
    }

    public function store(Request $request, VoiceNoteSettings $notes, DictationSettings $dictation, VoiceNoteDrafts $drafts): JsonResponse
    {
        if (! $notes->voiceNotesEnabled()) {
            return $this->fail('Voice notes are not available yet.', 404);
        }

        $data = $request->validate([
            // 5 minutes of Opus is ~2.5 MB and of 16 kHz WAV ~9.6 MB: 20 MB leaves room for either.
            'audio' => ['required', 'file', 'max:20480', 'mimetypes:audio/wav,audio/x-wav,audio/wave,audio/ogg,audio/mpeg,audio/mp4,audio/webm,video/webm'],
            'surface' => array_merge(['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,23}$/'],
                $dictation->surfaces() === [] ? [] : [\Illuminate\Validation\Rule::in($dictation->surfaces())]),
            'language' => ['nullable', 'string', 'max:8'],
        ], [
            'audio.required' => 'No recording arrived. Try recording again.',
            'audio.max' => 'That voice note is too long. Keep it under five minutes.',
            'audio.mimetypes' => 'That recording format is not supported.',
        ]);

        // Exact for WAV; a compressed note is bounded by its size above.
        $bytes = (string) file_get_contents($request->file('audio')->getRealPath());
        if (str_starts_with($bytes, 'RIFF') && DictationTranscriber::seconds($bytes) > $notes->voiceNoteMaxSeconds() + 5) {
            return $this->fail('That voice note is too long. Keep it under '.intdiv($notes->voiceNoteMaxSeconds(), 60).' minutes.', 422);
        }

        try {
            $id = $drafts->create($request->user(), $request->file('audio'), $data['surface'], $data['language'] ?? null);
        } catch (Throwable $e) {
            report($e);

            return $this->fail('We could not keep your voice note just now. Please try again.', 500);
        }

        return $this->ok(['id' => $id, 'status' => 'transcribing'], 202);
    }

    public function show(Request $request, string $id, VoiceNoteDrafts $drafts): JsonResponse
    {
        $draft = $drafts->find($request->user(), $id);

        return $draft === null ? $this->fail('That voice note is no longer here.', 404) : $this->ok($draft);
    }

    private function ok(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'Success', 'data' => $data], $status);
    }

    private function fail(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
