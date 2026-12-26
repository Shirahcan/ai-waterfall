<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Shirahcan\AiClient\DocumentTranslation;
use Throwable;

/**
 * The answers behind "This document is in French. View in ..." (1.117.0), for every product: what ai-ui's
 * `TranslatedDocument` asks, answered from {@see TranslatedViews}. The product has already decided that this person may
 * open this document.
 *
 * ⚠ A WORKING translation, never certified: served inline, `no-store`, under a name that says so.
 *
 * WHICH AI JUSTIFICATION: a user asked (picked a language, or pressed "Check the language"). Nothing else here uses AI.
 */
class TranslatedViewAnswers
{
    /** What the route's action calls the step. */
    public const STEP = 'translated_view_step';

    /** step => [method, what follows the document's path] */
    public const STEPS = [
        'show' => ['GET', ''],
        'store' => ['POST', ''],
        'file' => ['GET', '/file'],
        'language' => ['PUT', '/language'],
        'passages' => ['GET', '/passages'],
        'correct' => ['PUT', '/passages'],
        'report' => ['POST', '/report'],
    ];

    /** As long as a passage can be: a whole page of dense text. */
    private const PASSAGE_MAX = 5000;

    public function __construct(private TranslatedViews $views) {}

    public function to(Request $request, TranslatedViewReader $who): Response|JsonResponse
    {
        $step = (string) ($request->route()?->getAction(self::STEP) ?? 'show');
        if (in_array($step, ['passages', 'correct'], true) && ! $who->mayReword) {
            return $this->refuse('Only our team can change the words of a translation. You can report a mistake.', 403);
        }

        try {
            return match ($step) {
                'show' => $this->state($request, $who, $request->query('language')),
                'store' => $this->store($request, $who),
                'file' => $this->file($request, $who),
                'language' => $this->language($request, $who),
                'passages' => $this->passages($request, $who),
                'correct' => $this->correct($request, $who),
                'report' => $this->report($request, $who),
            };
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return $this->refuse('The translation service did not answer. Try again in a moment.', 503);
        }
    }

    /** With `language`: view it in that. Without: read which language the document is in. */
    private function store(Request $request, TranslatedViewReader $who): JsonResponse
    {
        if (! $request->filled('language')) {
            $this->views->check($who->ref);

            return $this->state($request, $who, null, 202);
        }
        $target = $this->target($request);

        return $this->afterLayout($request, $who, $target, $this->views->choose($who->ref, $who->reader, $target), 202);
    }

    private function file(Request $request, TranslatedViewReader $who): Response|JsonResponse
    {
        $file = $this->views->file($who->ref, $this->target($request));

        return $file === null ? $this->refuse('The translation is not ready yet.', 409) : new Response($file['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="working-translation.pdf"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** The document is not in what was detected: `language` is what it is in, `view` what the reader is viewing it in. */
    private function language(Request $request, TranslatedViewReader $who): JsonResponse
    {
        $language = $request->validate([
            'language' => ['required', 'string', Rule::in(array_column(Languages::all(), 'code'))],
        ])['language'];

        return $this->views->correctLanguage($who->ref, $language, $who->reader)
            ? $this->state($request, $who, $request->input('view'))
            : $this->refuse('That language could not be saved for this document.', 422);
    }

    private function passages(Request $request, TranslatedViewReader $who): JsonResponse
    {
        $passages = $this->views->passages($who->ref, $this->target($request));

        return $passages === null ? $this->refuse('The translation is not ready yet.', 409) : $this->ok($passages);
    }

    /** `original` should read `text`; `text` null goes back to the first wording. */
    private function correct(Request $request, TranslatedViewReader $who): JsonResponse
    {
        $target = $this->target($request);
        $data = $request->validate([
            'original' => ['required', 'string', 'max:'.self::PASSAGE_MAX],
            'text' => ['present', 'nullable', 'string', 'max:'.self::PASSAGE_MAX],
        ]);
        $text = trim((string) $data['text']);
        $again = $text === ''
            ? $this->views->undoPassage($who->ref, $target, $data['original'])
            : $this->views->correctPassage($who->ref, $target, $data['original'], $text, $who->reader);

        return $this->afterLayout($request, $who, $target, $again);
    }

    /** Something is wrong the reader does not correct themselves: the product listens for {@see TranslationReported}. */
    private function report(Request $request, TranslatedViewReader $who): JsonResponse
    {
        $target = $this->target($request);
        $note = $request->validate(['note' => ['required', 'string', 'max:2000']])['note'];
        $this->views->report($who->ref, $target, $note, $who->reader);

        return $this->ok(null, 201);
    }

    private function afterLayout(Request $request, TranslatedViewReader $who, string $target, DocumentTranslation $t, int $status = 200): JsonResponse
    {
        return $t->isFailed()
            ? $this->refuse($t->error ?: 'The translation could not be started.', 422)
            : $this->state($request, $who, $target, $status);
    }

    private function state(Request $request, TranslatedViewReader $who, mixed $target, int $status = 200): JsonResponse
    {
        $likely = [...$who->likely, ...Languages::fromHeader($request->header('Accept-Language'))];

        return $this->ok($this->views->state($who->ref, $who->reader, $likely, is_string($target) ? $target : null), $status);
    }

    private function target(Request $request): string
    {
        return $request->validate(['language' => ['required', 'string', Rule::in(Languages::targets())]])['language'];
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return new JsonResponse(['success' => true, 'data' => $data], $status);
    }

    private function refuse(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['success' => false, 'message' => $message], $status);
    }
}
