<?php

namespace Shirahcan\AiClient\Laravel\DocumentQuality;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Where the browser asks what was found about the documents it has just sent (1.134.0).
 *
 *   UploadCheckRoutes::mount();   // POST ai/upload-checks {passes: [...]} -> {data: {notes: {pass: note|null}}}
 *
 * ⚠ No sign-in is needed: an upload may come before the person has an account. The sealed pass is the permission, and the
 * answer says only whether the file can be read, never what it is.
 */
final class UploadCheckRoutes
{
    public const LIMITER = 'ai-upload-checks';

    public static function mount(string $path = 'ai/upload-checks', string $name = 'ai.upload-checks'): void
    {
        Route::post(trim($path, '/'), [self::class, 'show'])->middleware('throttle:'.self::LIMITER)->name($name);
    }

    public function show(Request $request, UploadChecks $checks): JsonResponse
    {
        $passes = $request->validate(['passes' => 'required|array|max:30', 'passes.*' => 'required|string|max:600'])['passes'];

        return response()->json(['success' => true, 'data' => ['notes' => (object) $checks->answers(array_values(array_unique($passes)))]]);
    }
}
