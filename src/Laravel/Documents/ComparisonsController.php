<?php

namespace Shirahcan\AiClient\Laravel\Documents;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Behind ai-ui's comparison screens (1.119.0, Portify plan shared-document-tools-2-2026-12-26, 05).
 *
 *   POST <prefix>                before, after, language?        202 the state
 *   GET  <prefix>/{id}                                           the state
 *   GET  <prefix>/{id}/file?side=before|after                    the PDF the marks are drawn on
 *
 * Justification for the AI calls: a person brought two files and asked what changed between them.
 */
final class ComparisonsController extends Controller
{
    public function __construct(private readonly Comparisons $comparisons) {}

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'before' => ['required', 'file', 'max:15360'],
            'after' => ['required', 'file', 'max:15360'],
            'language' => ['nullable', 'string', 'max:40', 'regex:/^[\pL \-]+$/u'],
        ], [
            'before.required' => 'Choose the earlier version.', 'after.required' => 'Choose the later version.',
            '*.max' => 'That file is over 15 MB.', '*.uploaded' => 'That file did not arrive. It may be too big; try again.',
        ]);
        $file = fn (UploadedFile $f) => ['bytes' => (string) $f->get(), 'name' => (string) $f->getClientOriginalName()];

        return self::answer(fn () => $this->comparisons->start(
            $request->user() ?? abort(401), $file($request->file('before')), $file($request->file('after')), language: $data['language'] ?? 'English'), 202);
    }

    public function show(Request $request, string $comparison): JsonResponse
    {
        return self::answer(fn () => $this->comparisons->state($request->user() ?? abort(401), $comparison));
    }

    public function file(Request $request, string $comparison): Response
    {
        try {
            $bytes = $this->comparisons->file($request->user() ?? abort(401), $comparison, (string) $request->query('side'));
        } catch (Throwable $e) {
            return self::refused($e);
        }

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store']);
    }

    /**
     * For a product's own route that compares two files it holds: the same answers, in the same words.
     *
     * @param  Closure(): array<string, mixed>  $ask
     */
    public static function answer(Closure $ask, int $status = 200): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'message' => 'Success', 'data' => $ask()], $status);
        } catch (Throwable $e) {
            return self::refused($e);
        }
    }

    private static function refused(Throwable $e): JsonResponse
    {
        if ($e instanceof HttpExceptionInterface) {
            throw $e;
        }
        if ($e instanceof AiRequestRefusedException) {  // in words for the person: a file nobody can open, a locked one
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
        report($e);

        return response()->json(['success' => false, 'message' => 'Documents cannot be compared right now. Your files are unchanged; try again in a minute.'], 503);
    }
}
