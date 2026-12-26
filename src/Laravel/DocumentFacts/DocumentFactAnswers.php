<?php

namespace Shirahcan\AiClient\Laravel\DocumentFacts;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The answers behind ai-ui's `DocumentFacts` (1.118.0): what was read out of a document, and a person's "that is right"
 * or their own value. The product has already decided that this person may open this document. No AI runs here.
 */
class DocumentFactAnswers
{
    /** What the route's action calls the step. */
    public const STEP = 'document_fact_step';

    public function __construct(private DocumentFacts $facts) {}

    public function to(Request $request, DocumentFactReader $who): JsonResponse
    {
        return $request->route()?->getAction(self::STEP) === 'decide' ? $this->decide($request, $who) : $this->show($who);
    }

    private function show(DocumentFactReader $who): JsonResponse
    {
        $facts = $this->facts->of($who->ref);
        if ($who->keys !== []) {
            $by = array_column($facts, null, 'key');
            $facts = array_values(array_filter(array_map(fn (string $k) => $by[$k] ?? null, $who->keys)));
        }

        // Who decided is the product's business (it knows names), so an account id never reaches the page.
        return $this->ok(['may_decide' => $who->mayDecide, 'facts' => array_map(fn (array $f) => array_diff_key($f, ['decided_by' => 1]), $facts)]);
    }

    /** `value` is what the person saw and agrees with, or what it should be; null: the document has none. */
    private function decide(Request $request, DocumentFactReader $who): JsonResponse
    {
        if (! $who->mayDecide) {
            return $this->refuse('You can see what was read from this document, but not change it.', 403);
        }
        $key = (string) $request->validate(['key' => ['required', 'string', 'max:64']])['key'];
        $value = $request->validate(['value' => array_merge(['present', 'nullable'],
            DocumentFacts::isDate($key) ? ['date_format:Y-m-d'] : ['max:500'])],
            ['value.date_format' => 'Give the whole date: year, month and day.'])['value'];
        if ($who->keys !== [] && ! in_array($key, $who->keys, true)) {
            return $this->refuse('Nothing was read about that from this document.', 404);
        }
        $value = is_string($value) && trim($value) === '' ? null : $value;

        $decision = DB::transaction(function () use ($who, $key, $value) {
            $decision = $this->facts->decide($who->ref, $key, $value, $who->person);
            if ($decision !== null && $who->decided !== null) {
                ($who->decided)($key, $value, $decision);
            }

            return $decision;
        });

        return $decision === null ? $this->refuse('Nothing was read about that from this document.', 404) : $this->show($who);
    }

    private function ok(mixed $data): JsonResponse
    {
        return new JsonResponse(['success' => true, 'data' => $data]);
    }

    private function refuse(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['success' => false, 'message' => $message], $status);
    }
}
