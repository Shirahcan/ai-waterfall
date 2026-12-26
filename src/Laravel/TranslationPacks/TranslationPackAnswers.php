<?php

namespace Shirahcan\AiClient\Laravel\TranslationPacks;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Shirahcan\AiClient\Laravel\DocumentLanguages\Languages;
use Shirahcan\AiClient\Laravel\Fillable\CannotDoThat;

/** The answers behind ai-ui's `GetTranslated`: the side that asks for a translation and decides on it (1.127.0). */
class TranslationPackAnswers
{
    use Answering;

    public const STEP = 'translation_pack_step';

    private const FILES = ['original', 'draft', 'translation', 'affidavit', 'result'];

    public function __construct(private TranslationPacks $packs, private PackFiles $files) {}

    public function to(Request $request, TranslationPackSender $who): JsonResponse|Response
    {
        $step = (string) $request->route()?->getAction(self::STEP);
        $pack = $this->packs->latest($who->subjectRef)[$who->documentRef] ?? null;

        return $this->said(function () use ($step, $request, $who, $pack) {
            if ($step === 'show' || $step === '') {
                return $this->show($who, $pack);
            }
            if ($step !== 'file' && ! $who->mayAsk) {
                return $this->refuse('You can see where this translation stands, but not change it.', 403);
            }
            if ($step === 'ask') {
                return $this->show($who, $this->ask($request, $who));
            }
            if ($pack === null) {
                return $this->refuse('Nobody was asked to translate this document yet.', 404);
            }
            if ($step === 'file') {
                return $this->sendFile($this->files, $pack, (string) $request->route('which'), self::FILES);
            }
            match ($step) {
                'remind' => $this->packs->remind($pack),
                'again' => $this->packs->again($pack, (string) $request->validate(['note' => ['required', 'string', 'max:2000']])['note']),
                'accept' => $this->packs->accept($pack, $who->use),
                'cancel' => $this->packs->cancel($pack),
                default => throw new CannotDoThat('That cannot be done here.'),
            };

            return $this->show($who, $pack->refresh());
        });
    }

    private function ask(Request $request, TranslationPackSender $who): TranslationPack
    {
        $asked = $request->validate([
            'name' => ['required', 'string', 'max:150'], 'email' => ['required', 'email', 'max:200'],
            'to' => ['required', 'string', 'max:12'], 'message' => ['nullable', 'string', 'max:2000'], 'not_barred' => ['required', 'boolean'],
        ], ['name.required' => 'Write the translator\'s name.', 'email.required' => 'Write their email address.', 'email.email' => 'That does not look like an email address.']);

        return $this->packs->ask($who->subjectRef, $who->documentRef, $who->person, ($who->document)(),
            ['not_barred' => (bool) $asked['not_barred']] + $asked, ($who->onTheFile)());
    }

    private function show(TranslationPackSender $who, ?TranslationPack $pack): JsonResponse
    {
        // What was agreed when it was asked; a new ask reads the rule as it is now.
        $rule = $pack?->isOpen() ? $pack->theRule() : $this->packs->rule($who->subjectRef);

        return $this->data([
            'may_ask' => $who->mayAsk,
            'rule' => $rule === null ? null : ['languages' => array_map(fn ($c) => ['code' => $c, 'name' => Languages::name($c)], $rule->languages)]
                + array_diff_key($rule->toArray(), ['declaration' => 1]),
            'pack' => $pack === null ? null : [
                'status' => $pack->status, 'translator' => $pack->translator_name, 'email' => $pack->translator_email,
                'from' => $pack->from_language === null ? null : Languages::name($pack->from_language), 'to' => Languages::name($pack->to_language),
                'draft' => $pack->draft_state, 'standing' => $pack->standing, 'expires_at' => $pack->expires_at?->toIso8601String(),
                'association' => $pack->answers['association'] ?? null, 'member_number' => $pack->answers['member_number'] ?? null,
                'contact' => $pack->answers['contact'] ?? null, 'signed_at' => $pack->signed_at?->toIso8601String(),
                // The words somebody agreed to and the address they used are in the file's own record, not on this screen.
                'events' => array_map(fn ($e) => array_intersect_key($e, ['what' => 1, 'at' => 1, 'note' => 1, 'reason' => 1]), $pack->events ?? []),
                'files' => (object) $this->names($pack, self::FILES),
            ],
        ]);
    }
}
