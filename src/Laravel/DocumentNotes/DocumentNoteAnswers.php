<?php

namespace Shirahcan\AiClient\Laravel\DocumentNotes;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The answers behind ai-ui's `DocumentNotes` (1.121.0). The product has already decided that this person may open this
 * document, and says with {@see DocumentNoteReader} whether they are the team. Every answer is the whole list, so the page
 * never has to guess. No AI runs here.
 */
class DocumentNoteAnswers
{
    /** What the route's action calls the step. */
    public const STEP = 'document_note_step';

    /** As much as anybody writes on a page, and as many as anybody reads on a file. */
    public const LONGEST = 2000;

    public const MOST = 200;

    public function __construct(private DocumentNotes $notes) {}

    public function to(Request $request, DocumentNoteReader $who): JsonResponse
    {
        $step = (string) $request->route()?->getAction(self::STEP);
        if ($step === 'show' || $step === '') {
            return $this->show($who);
        }
        if (! $who->mayWrite) {
            return $this->refuse('You can read the notes on this document, but not add to them.', 403);
        }
        if (! $who->team && ! in_array($step, ['answer', 'done'], true)) {
            return $this->refuse('Only the people working on this can write a note on it. You can answer the ones you were sent.', 403);
        }

        return match ($step) {
            'add' => $this->add($request, $who),
            'send' => $this->send($request, $who),
            default => $this->change($step, $request, $who),
        };
    }

    private function show(DocumentNoteReader $who): JsonResponse
    {
        $notes = $this->notes->of($who->ref, $who->team);
        $ids = [];
        foreach ($notes as $n) {
            array_push($ids, $n['by'], ...array_column($n['answers'], 'by'));
        }
        $names = $who->names !== null && $ids !== [] ? ($who->names)(array_values(array_unique($ids))) : [];
        // An account id never reaches the page: a name, and whether it is their own.
        $said = fn (array $s) => ['by' => $names[$s['by']] ?? null, 'mine' => $s['by'] === $who->person] + $s;

        return new JsonResponse(['success' => true, 'data' => ['team' => $who->team, 'may_write' => $who->mayWrite, 'sent_to' => $who->team ? $who->sentTo : null,
            'notes' => array_map(fn (array $n) => ['answers' => array_map($said, $n['answers'])] + array_diff_key($said($n), ['done_by' => 1]), $notes)]]);
    }

    private function add(Request $request, DocumentNoteReader $who): JsonResponse
    {
        $place = $request->validate([
            'page' => ['required', 'integer', 'min:1', 'max:5000'],
            'x' => ['required', 'numeric', 'between:0,1'], 'y' => ['required', 'numeric', 'between:0,1'],
            'w' => ['nullable', 'required_with:h', 'numeric', 'between:0,1'], 'h' => ['nullable', 'required_with:w', 'numeric', 'between:0,1'],
        ]);
        $text = $this->words($request);
        if (count($this->notes->of($who->ref, true)) >= self::MOST) {
            return $this->refuse('This document already has '.self::MOST.' notes, which is as many as it can hold.', 422);
        }
        // A box that runs off the page ends at its edge.
        $box = isset($place['w'], $place['h']);
        $this->notes->add($who->ref, ['page' => (int) $place['page'], 'x' => (float) $place['x'], 'y' => (float) $place['y'],
            'w' => $box ? min((float) $place['w'], 1 - (float) $place['x']) : null, 'h' => $box ? min((float) $place['h'], 1 - (float) $place['y']) : null],
            $text, $who->person);

        return $this->show($who);
    }

    /** `ids` empty or absent: every private note that is still open. */
    private function send(Request $request, DocumentNoteReader $who): JsonResponse
    {
        if ($who->sentTo === null) {
            return $this->refuse('There is nobody to send these notes to.', 422);
        }
        $ids = $request->validate(['ids' => ['nullable', 'array', 'max:'.self::MOST], 'ids.*' => ['string', 'max:26']])['ids'] ?? null;
        foreach ($this->notes->send($who->ref, $who->person, $ids ?: null) as $id) {
            $who->happened !== null && ($who->happened)('sent', $id);
        }

        return $this->show($who);
    }

    private function change(string $step, Request $request, DocumentNoteReader $who): JsonResponse
    {
        $id = (string) $request->route('note');
        $note = $this->notes->find($who->ref, $id, $who->team);
        if ($note === null) {
            return $this->refuse('That note is not there any more.', 404);
        }
        if ($step === 'reword' && ! $this->notes->reword($who->ref, $id, $this->words($request))) {
            return $this->refuse('This note was already sent, so its words stay as they were read. Answer it to add something.', 409);
        }
        if ($step === 'remove') {
            $this->notes->remove($who->ref, $id);
        }
        if ($step === 'done') {
            $this->notes->done($who->ref, $id, $request->validate(['done' => ['required', 'boolean']])['done'], $who->person);
        }
        if ($step === 'answer') {
            $this->notes->answer($id, $this->words($request), $who->person, $who->team);
            // An answer among the team on a private note is nobody else's news.
            $note->sent_at !== null && $who->happened !== null && ($who->happened)('answered', $id);
        }

        return $this->show($who);
    }

    private function words(Request $request): string
    {
        return trim($request->validate(['text' => ['required', 'string', 'max:'.self::LONGEST]],
            ['text.required' => 'Write the note first.', 'text.max' => 'That is longer than a note can be ('.self::LONGEST.' characters).'])['text']);
    }

    private function refuse(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['success' => false, 'message' => $message], $status);
    }
}
