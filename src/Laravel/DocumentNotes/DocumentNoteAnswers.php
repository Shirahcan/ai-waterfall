<?php

namespace Shirahcan\AiClient\Laravel\DocumentNotes;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Shirahcan\AiClient\AiDocuments;
use Shirahcan\AiClient\DocumentToolRun;
use Shirahcan\AiClient\Exceptions\AiPausedException;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;
use Throwable;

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

    private const DRAFTS_AN_HOUR = 60;

    /** The words printed on a copy, in the languages ai-ui's panel speaks. */
    private const PRINTED = [
        'en' => ['title' => 'Notes on %s', 'page' => 'Page', 'done' => 'Done', 'team' => 'Only your team', 'when' => 'MMM D, YYYY, h:mm A'],
        'fr' => ['title' => 'Notes sur %s', 'page' => 'Page', 'done' => 'Réglée', 'team' => 'Votre équipe seulement', 'when' => 'D MMM YYYY, HH:mm'],
    ];

    public function __construct(private DocumentNotes $notes) {}

    public function to(Request $request, DocumentNoteReader $who): JsonResponse
    {
        $step = (string) $request->route()?->getAction(self::STEP);
        if ($step === 'show' || $step === '') {
            return $this->show($who);
        }
        if ($step === 'copy') {
            return $this->copy($request, $who);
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
            'draft' => $this->draft($request, $who),
            'drafted' => $this->drafted($request, $who),
            default => $this->change($step, $request, $who),
        };
    }

    private function show(DocumentNoteReader $who): JsonResponse
    {
        return new JsonResponse(['success' => true, 'data' => ['team' => $who->team, 'may_write' => $who->mayWrite, 'sent_to' => $who->team ? $who->sentTo : null,
            'copy' => $who->file !== null, 'drafts' => self::mayDraft($who), 'notes' => $this->seen($who)]]);
    }

    /** @return list<array<string, mixed>>  the notes as this person sees them, in the order they are numbered */
    private function seen(DocumentNoteReader $who): array
    {
        $notes = $this->notes->of($who->ref, $who->team);
        $ids = [];
        foreach ($notes as $n) {
            array_push($ids, $n['by'], ...array_column($n['answers'], 'by'));
        }
        $names = $who->names !== null && $ids !== [] ? ($who->names)(array_values(array_unique($ids))) : [];
        // An account id never reaches the page: a name, and whether it is their own.
        $said = fn (array $s) => ['by' => $names[$s['by']] ?? null, 'mine' => $s['by'] === $who->person] + $s;

        return array_values(array_map(fn (array $n) => ['answers' => array_map($said, $n['answers'])] + array_diff_key($said($n), ['done_by' => 1]), $notes));
    }

    /** The document with what this person sees printed on it (1.126.0). `tz` and `locale` are their screen's. */
    private function copy(Request $request, DocumentNoteReader $who): JsonResponse
    {
        $notes = $this->seen($who);
        if ($who->file === null || $notes === []) {
            return $this->refuse('There are no notes to put on a copy.', 404);
        }
        $locale = $request->query('locale') === 'fr' ? 'fr' : 'en';
        $say = self::PRINTED[$locale];
        $tz = in_array($request->query('tz'), timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true) ? $request->query('tz') : 'UTC';
        $print = fn (array $s, ?string $flag) => ['text' => $s['text'], 'by' => $s['by'], 'flag' => $flag,
            'at' => $s['at'] ? Carbon::parse($s['at'], 'UTC')->tz($tz)->locale($locale)->isoFormat($say['when']) : null];
        $printed = array_map(fn (array $n) => ['page' => $n['page'], 'x' => $n['x'], 'y' => $n['y'], 'w' => $n['w'], 'h' => $n['h'],
            'answers' => array_map(fn (array $a) => $print($a, $who->team && ($a['team_only'] ?? false) ? $say['team'] : null), $n['answers'])]
            + $print($n, implode(', ', array_filter([$who->team && $n['sent_at'] === null ? $say['team'] : null, $n['done_at'] !== null ? $say['done'] : null])) ?: null), $notes);
        try {
            [$bytes, $name, $sent] = $this->pages($who);
            $pdf = app(AiDocuments::class)->withNotes($bytes, $sent, $printed, sprintf($say['title'], $name), $say['page']);
        } catch (AiRequestRefusedException $e) {  // in words for the person: damaged, locked
            return $this->refuse($e->getMessage(), 422);
        } catch (Throwable $e) {
            report($e);

            return $this->refuse('The copy could not be made right now. The document and its notes are unchanged; try again in a moment.', 503);
        }

        return new JsonResponse(['success' => true, 'data' => ['name' => pathinfo($name, PATHINFO_FILENAME).' (notes).pdf', 'pdf' => base64_encode($pdf)]]);
    }

    /** @return array{string, string, string}  the document as a PDF or a picture, its own name, and the name to send it by */
    private function pages(DocumentNoteReader $who): array
    {
        [$bytes, $name] = ($who->file)();
        $picture = @getimagesizefromstring($bytes) !== false;
        if (! $picture && ! str_starts_with($bytes, '%PDF-')) {
            $bytes = app(AiDocuments::class)->asPdf($bytes, $name);
        }

        return [$bytes, $name, $picture ? $name : 'document.pdf'];
    }

    private static function mayDraft(DocumentNoteReader $who): bool
    {
        return $who->drafts && $who->file !== null && $who->team && $who->mayWrite;
    }

    /** A note about the place pointed at, proposed (1.128.0). Nothing is kept: it becomes a note only when the person saves it. */
    private function draft(Request $request, DocumentNoteReader $who): JsonResponse
    {
        $place = $this->place($request);
        $said = trim((string) ($request->validate(['text' => ['nullable', 'string', 'max:'.self::LONGEST]])['text'] ?? ''));
        if (! self::mayDraft($who)) {
            return $this->refuse('Notes cannot be drafted for this document. You can write it yourself.', 403);
        }
        if (! RateLimiter::attempt('ai-note-draft:'.$who->person, self::DRAFTS_AN_HOUR, fn () => true, 3600)) {
            return $this->refuse('That is many drafts in one hour. Write this one yourself, or try again later.', 429);
        }

        return $this->proposed($who, function () use ($who, $place, $said, $request) {
            [$bytes, , $sent] = $this->pages($who);

            return app(AiDocuments::class)->noteDraft($bytes, $sent, $place, $who->about, $said !== '' ? $said : null, $request->input('locale') === 'fr' ? 'fr' : 'en');
        });
    }

    private function drafted(Request $request, DocumentNoteReader $who): JsonResponse
    {
        try {
            [$ref, $person, $id] = json_decode(Crypt::decryptString((string) $request->query('draft')), true);
        } catch (Throwable) {
            [$ref, $person, $id] = [null, null, null];
        }
        // Somebody's draft, on this document, is theirs alone.
        if ($id === null || $ref !== $who->ref || $person !== $who->person) {
            return $this->refuse('That draft is not there any more. Ask for a new one.', 404);
        }

        return $this->proposed($who, fn () => app(AiDocuments::class)->noteDraftStatus($id), asked: true);
    }

    /**
     * Asked again while it is being written, it answers 202 `pending` (1.136.0): whoever asks (the page, a test walk) may
     * simply ask the same address again. The first answer does not, since asking THAT again would start another draft.
     *
     * @param  \Closure(): array{id: string, status: string, note: ?string}  $ask
     */
    private function proposed(DocumentNoteReader $who, \Closure $ask, bool $asked = false): JsonResponse
    {
        try {
            $draft = $ask();
        } catch (AiRequestRefusedException $e) {
            return $this->refuse($e->getMessage(), 422);
        } catch (Throwable $e) {
            $e instanceof AiPausedException || report($e);  // paused is the product's own choice, not a fault

            return $this->refuse('A note cannot be drafted right now. You can write it yourself.', 503);
        }
        if ($draft['status'] === DocumentToolRun::FAILED) {
            return $this->refuse('A note could not be drafted for this place. You can write it yourself.', 422);
        }

        $ready = $draft['status'] === DocumentToolRun::READY;
        $pending = $asked && ! $ready;

        return new JsonResponse(['success' => true, 'data' => ['draft' => Crypt::encryptString((string) json_encode([$who->ref, $who->person, $draft['id']])),
            'ready' => $ready, 'text' => $draft['note']] + ($pending ? ['pending' => true] : [])], $pending ? 202 : 200);
    }

    /** @return array{page: int, x: float, y: float, w: ?float, h: ?float}  a box that runs off the page ends at its edge */
    private function place(Request $request): array
    {
        $place = $request->validate([
            'page' => ['required', 'integer', 'min:1', 'max:5000'],
            'x' => ['required', 'numeric', 'between:0,1'], 'y' => ['required', 'numeric', 'between:0,1'],
            'w' => ['nullable', 'required_with:h', 'numeric', 'between:0,1'], 'h' => ['nullable', 'required_with:w', 'numeric', 'between:0,1'],
        ]);
        $box = isset($place['w'], $place['h']);

        return ['page' => (int) $place['page'], 'x' => (float) $place['x'], 'y' => (float) $place['y'],
            'w' => $box ? min((float) $place['w'], 1 - (float) $place['x']) : null, 'h' => $box ? min((float) $place['h'], 1 - (float) $place['y']) : null];
    }

    private function add(Request $request, DocumentNoteReader $who): JsonResponse
    {
        $place = $this->place($request);
        $text = $this->words($request);
        if (count($this->notes->of($who->ref, true)) >= self::MOST) {
            return $this->refuse('This document already has '.self::MOST.' notes, which is as many as it can hold.', 422);
        }
        $this->notes->add($who->ref, $place, $text, $who->person);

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
