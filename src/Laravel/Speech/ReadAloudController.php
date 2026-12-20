<?php

namespace Shirahcan\AiClient\Laravel\Speech;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * An answer read aloud in the studio voice, streamed by polling (1.91, self-hosted-stt 04d).
 *
 *   GET    <prefix>/voices                     {default, voices}              the assistant's voice and the others (1.92)
 *   POST   <prefix>/reading                    202 {id, sentences}            queues ONE job for the whole answer; `voice` optional
 *   GET    <prefix>/reading/{id}               {id, status, sentences, ready, failed}
 *   GET    <prefix>/reading/{id}/clip/{index}  audio/mpeg                      once that sentence's clip is made
 *   DELETE <prefix>/reading/{id}               stop: no more clips, the made ones deleted
 *
 * No voice is made inside a request; every route only reads or queues. Same estate shape: {success, message, data}.
 */
final class ReadAloudController extends Controller
{
    /**
     * GET <prefix>/voices (1.92): the assistant's own voice and the others a person may pick instead.
     * {default, voices: [{id, label, gender, accent, language, description}]}; the default is always among them.
     */
    public function voices(ReadAloudSettings $settings, ReadAloudVoices $voices): JsonResponse
    {
        $default = $settings->readAloudEnabled() ? $settings->readAloudVoice() : null;
        if ($default === null) {
            return $this->fail('Reading aloud in the studio voice is not available.', 404);
        }
        $list = $voices->all();
        if (! in_array($default, array_column($list, 'id'), true)) {
            array_unshift($list, ['id' => $default, 'label' => $default, 'gender' => null, 'accent' => null, 'language' => null, 'description' => null]);
        }

        // 1.93: how long the panel waits for the first clip; null keeps the panel's own default.
        $wait = $settings instanceof ReadAloudGrace ? max(1, $settings->firstClipWaitSeconds()) : null;

        return $this->ok(['default' => $default, 'voices' => $list, 'wait_seconds' => $wait]);
    }

    public function store(Request $request, ReadAloudSettings $settings, Readings $readings, ReadAloudVoices $voices): JsonResponse
    {
        $default = $settings->readAloudEnabled() ? $settings->readAloudVoice() : null;
        if ($default === null) {
            return $this->fail('Reading aloud in the studio voice is not available.', 404);
        }
        $data = $request->validate([
            'text' => ['required', 'string', 'max:20000'],
            'language' => ['nullable', 'string', 'max:8'],
            // 1.92: a voice the person picked in the chat panel instead of the assistant's own.
            'voice' => ['nullable', 'string', 'max:40'],
        ]);
        $voice = isset($data['voice']) && $data['voice'] !== '' ? $data['voice'] : null;
        if ($voice !== null && ! $voices->allows($voice, $default)) {
            return $this->fail('That voice is not one you can pick.', 422);
        }
        try {
            $reading = $readings->create($request->user(), $data['text'], $data['language'] ?? null, $voice);
        } catch (Throwable $e) {
            report($e);

            return $this->fail('Reading aloud could not start just now.', 500);
        }
        if ($reading['sentences'] === []) {
            return $this->fail('There is nothing to read aloud.', 422);
        }

        return $this->ok($reading, 202);
    }

    public function show(Request $request, string $id, Readings $readings): JsonResponse
    {
        $reading = $readings->find($request->user(), $id);

        return $reading === null ? $this->fail('That reading is no longer here.', 404) : $this->ok($reading);
    }

    public function clip(Request $request, string $id, int $index, Readings $readings): Response
    {
        $audio = $readings->clip($request->user(), $id, $index);
        if ($audio === null) {
            return $this->fail('That part is not ready.', 404);
        }

        return response($audio, 200, ['Content-Type' => 'audio/mpeg', 'Cache-Control' => 'private, no-store']);
    }

    public function destroy(Request $request, string $id, Readings $readings): JsonResponse
    {
        return $readings->stop($request->user(), $id) ? $this->ok(['id' => $id, 'status' => 'stopped']) : $this->fail('That reading is no longer here.', 404);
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
