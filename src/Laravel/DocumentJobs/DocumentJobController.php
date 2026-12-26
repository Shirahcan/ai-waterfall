<?php

namespace Shirahcan\AiClient\Laravel\DocumentJobs;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/** The file card's two requests ({@see DocumentJobRoutes}). Somebody else's job is a 404. */
class DocumentJobController
{
    public function __construct(private DocumentJobs $jobs) {}

    public function show(Request $request, string $kind, string $id): JsonResponse
    {
        return $this->answer('I could not check on that file just now. Try again in a moment.', function () use ($request, $kind, $id) {
            $state = $this->jobs->state($this->owner($request), $kind, $id);

            return $state === null ? $this->refuse('Not found', 404) : new JsonResponse(['success' => true, 'data' => $state]);
        });
    }

    public function file(Request $request, string $kind, string $id): Response|JsonResponse
    {
        return $this->answer('I could not fetch that file just now. Try again in a moment.', function () use ($request, $kind, $id) {
            $file = $this->jobs->file($this->owner($request), $kind, $id);
            if ($file === null) {
                return $this->refuse('Not found', 404);
            }
            $plain = preg_replace('/[^\x20-\x7E]|["\\\\]/', '', $file['filename']) ?: 'document';

            return new Response($file['bytes'], 200, [
                'Content-Type' => $file['content_type'],
                'Content-Disposition' => 'attachment; filename="'.$plain.'"; filename*=UTF-8\'\''.rawurlencode($file['filename']),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-store, private',
            ]);
        });
    }

    private function answer(string $sorry, Closure $do): Response|JsonResponse
    {
        try {
            return $do();
        } catch (Throwable $e) {
            report($e);

            return $this->refuse($sorry, 503);
        }
    }

    private function refuse(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['success' => false, 'message' => $message], $status);
    }

    private function owner(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
