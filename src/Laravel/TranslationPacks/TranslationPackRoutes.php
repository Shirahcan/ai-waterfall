<?php

namespace Shirahcan\AiClient\Laravel\TranslationPacks;

use Illuminate\Support\Facades\Route;

/**
 * The requests ai-ui's `GetTranslated` and `TranslatorPage` make (1.127.0):
 *
 *   TranslationPackRoutes::mount('cases/{case}/documents/{ref}/translation', [MyController::class, 'translation']);
 *   Route::middleware('throttle:30,1')->group(fn () => TranslationPackRoutes::mountDoor('translate-for/{token}'));
 *
 * The first is the product's own route and permission; the second needs no account, and no code of the product's.
 */
final class TranslationPackRoutes
{
    public const STEPS = [
        'show' => ['GET', ''],
        'ask' => ['POST', ''],
        'remind' => ['POST', '/remind'],
        'again' => ['POST', '/again'],
        'accept' => ['POST', '/accept'],
        'cancel' => ['POST', '/cancel'],
        'file' => ['GET', '/files/{which}'],
    ];

    public const DOOR = [
        'show' => ['GET', ''],
        'code' => ['POST', '/code'],
        'enter' => ['POST', '/enter'],
        'standing' => ['POST', '/standing'],
        'give' => ['POST', '/files/{which}'],
        'file' => ['GET', '/files/{which}'],
        'answer' => ['PUT', '/answers'],
        'finish' => ['POST', '/finish'],
        'decline' => ['POST', '/decline'],
    ];

    /** @param  array{class-string, string}  $action */
    public static function mount(string $path, array $action): void
    {
        self::each($path, self::STEPS, implode('@', $action), TranslationPackAnswers::STEP);
    }

    /** `{token}` must be in the path. */
    public static function mountDoor(string $path): void
    {
        self::each($path, self::DOOR, TranslatorAnswers::class.'@to', TranslatorAnswers::STEP);
    }

    /** @param  array<string, array{string, string}>  $steps */
    private static function each(string $path, array $steps, string $uses, string $as): void
    {
        foreach ($steps as $step => [$method, $end]) {
            Route::match([$method], trim($path, '/').$end, ['uses' => $uses, $as => $step]);
        }
    }
}
