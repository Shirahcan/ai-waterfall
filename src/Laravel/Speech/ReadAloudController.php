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
 *   POST   <prefix>/reading                    202 {id, sentences}            queues ONE job for the whole answer
 *   GET    <prefix>/reading/{id}               {id, status, sentences, ready, failed}
 *   GET    <prefix>/reading/{id}/clip/{index}  audio/mpeg                      once that sentence's clip is made
 *   DELETE <prefix>/reading/{id}               stop: no more clips, the made ones deleted
 *
 * No voice is made inside a request; every route only reads or queues. Same estate shape: {success, message, data}.
 */
final class ReadAloudController extends Controller
{
    public function store(Request $request, ReadAloudSettings $settings, Readings $readings): JsonResponse
    {
        if (! $settings->readAloudEnabled() || $settings->readAloudVoice() === null) {
            return $this->fail('Reading aloud in the studio voice is not available.', 404);
        }
        $data = $request->validate([
            'text' => ['required', 'string', 'max:20000'],
            'language' => ['nullable', 'string', 'max:8'],
        ]);
        try {
            $reading = $readings->create($request->user(), $data['text'], $data['language'] ?? null);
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
