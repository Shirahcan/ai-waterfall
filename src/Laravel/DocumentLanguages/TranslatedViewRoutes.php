<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

use Illuminate\Support\Facades\Route;

/**
 * Every request ai-ui's `TranslatedDocument` makes, for one kind of document (1.117.0). The product's action finds the
 * document, decides whether this person may open it, and hands over:
 *
 *   TranslatedViewRoutes::mount('documents/{document}/translation', [MyController::class, 'translation']);
 *
 *   public function translation(Request $request, string $document, TranslatedViewAnswers $answers) {
 *       // your own permission check first
 *       return $answers->to($request, new TranslatedViewReader($ref, $user->id, [$user->language], $isStaff));
 *   }
 */
final class TranslatedViewRoutes
{
    /** @param  array{class-string, string}  $action */
    public static function mount(string $path, array $action): void
    {
        $path = trim($path, '/');
        foreach (TranslatedViewAnswers::STEPS as $step => [$method, $under]) {
            Route::match([$method], $path.$under, ['uses' => implode('@', $action), TranslatedViewAnswers::STEP => $step]);
        }
    }
}
