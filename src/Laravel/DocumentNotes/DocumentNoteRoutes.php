<?php

namespace Shirahcan\AiClient\Laravel\DocumentNotes;

use Illuminate\Support\Facades\Route;

/**
 * The requests ai-ui's `DocumentNotes` makes, for one kind of document (1.121.0):
 *
 *   DocumentNoteRoutes::mount('documents/{document}/notes', [MyController::class, 'notes']);
 *
 *   public function notes(Request $request, string $document, DocumentNoteAnswers $answers) {
 *       // your own permission check first
 *       return $answers->to($request, new DocumentNoteReader($ref, $user->id, team: $isStaff, names: $names));
 *   }
 */
final class DocumentNoteRoutes
{
    public const STEPS = [
        'show' => ['GET', ''],
        'add' => ['POST', ''],
        'copy' => ['GET', '/copy'],
        'draft' => ['POST', '/draft'],
        'drafted' => ['GET', '/draft'],
        'send' => ['POST', '/send'],
        'reword' => ['PUT', '/{note}'],
        'remove' => ['DELETE', '/{note}'],
        'answer' => ['POST', '/{note}/answers'],
        'done' => ['PUT', '/{note}/done'],
    ];

    /** @param  array{class-string, string}  $action */
    public static function mount(string $path, array $action): void
    {
        foreach (self::STEPS as $step => [$method, $end]) {
            Route::match([$method], trim($path, '/').$end, ['uses' => implode('@', $action), DocumentNoteAnswers::STEP => $step]);
        }
    }
}
