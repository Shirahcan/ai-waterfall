<?php

namespace Shirahcan\AiClient\Laravel\DocumentSearch;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The answer behind ai-ui's `DocumentSearch`, for one collection of documents (a case, a file, a person):
 *
 *   Route::post('cases/{case}/documents/search', [MyController::class, 'search']);   // ⚠ POST: words typed in an address end up in logs
 *
 *   public function search(Request $request, string $case, DocumentSearchAnswers $answers) {
 *       // your own permission check, then every file THIS person may open: ref => name
 *       return $answers->to($request, $files);
 *   }
 */
class DocumentSearchAnswers
{
    public function __construct(private readonly DocumentSearch $search) {}

    /** @param  array<string, string>  $files */
    public function to(Request $request, array $files): JsonResponse
    {
        $typed = (string) $request->validate(['words' => ['required', 'string', 'min:2', 'max:200']],
            ['words.required' => 'Type what to look for.', 'words.min' => 'Type at least two letters.'])['words'];

        return new JsonResponse(['success' => true, 'data' => $this->search->find($files, $typed)]);
    }
}
