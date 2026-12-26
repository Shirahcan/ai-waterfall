<?php

namespace Shirahcan\AiClient\Laravel\DocumentFacts;

use Illuminate\Support\Facades\Route;

/**
 * The two requests ai-ui's `DocumentFacts` makes, for one kind of document (1.118.0):
 *
 *   DocumentFactRoutes::mount('documents/{document}/facts', [MyController::class, 'facts']);
 *
 *   public function facts(Request $request, string $document, DocumentFactAnswers $answers) {
 *       // your own permission check first
 *       return $answers->to($request, new DocumentFactReader($ref, $user->id, mayDecide: $isStaff));
 *   }
 */
final class DocumentFactRoutes
{
    /** @param  array{class-string, string}  $action */
    public static function mount(string $path, array $action): void
    {
        foreach (['show' => 'GET', 'decide' => 'PUT'] as $step => $method) {
            Route::match([$method], trim($path, '/'), ['uses' => implode('@', $action), DocumentFactAnswers::STEP => $step]);
        }
    }
}
