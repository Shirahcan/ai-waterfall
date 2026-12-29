<?php

namespace Shirahcan\AiClient\Laravel\BulkLetters;

use Illuminate\Support\Facades\Route;

/**
 * The requests ai-ui's `BulkLetter` screens make (1.132.0):
 *
 *   BulkLetterRoutes::mount('cases/{case}/letters-to-many', [MyController::class, 'letters']);
 *
 * The action is the product's own: it checks who may, then returns
 * `app(BulkLetterAnswers::class)->to($request, $subjectRef, $askedByRef)`.
 */
final class BulkLetterRoutes
{
    /** step => method, end of the address, how often a minute */
    public const STEPS = [
        'index' => ['GET', '', 60],
        'start' => ['POST', '', 30],
        'offered' => ['GET', '/offered', 60],
        'show' => ['GET', '/{letter}', 180],            // polled
        'keep' => ['PUT', '/{letter}', 180],            // saved as they work
        'sheet' => ['POST', '/{letter}/sheet', 10],     // asks a model
        'look' => ['GET', '/{letter}/look/{person}', 60],
        'send' => ['POST', '/{letter}/send', 10],
        'cancel' => ['POST', '/{letter}/cancel', 30],
        'again' => ['POST', '/{letter}/again', 10],
        'rest' => ['POST', '/{letter}/rest', 10],       // whoever was left out, in a new draft (1.150.0)
        'drop' => ['DELETE', '/{letter}', 30],
    ];

    /** @param  array{class-string, string}  $action */
    public static function mount(string $path, array $action): void
    {
        foreach (self::STEPS as $step => [$method, $end, $aMinute]) {
            Route::match([$method], trim($path, '/').$end, ['uses' => implode('@', $action), BulkLetterAnswers::STEP => $step])
                ->whereUuid(['letter', 'person'])
                // ⚠ Named for its step: without a name Laravel counts a person's requests everywhere as one number, and
                // saving as you work would use up Send.
                ->middleware("throttle:{$aMinute},1,bulk-letters-{$step}-");
        }
    }
}
