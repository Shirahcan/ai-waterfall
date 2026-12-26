<?php

namespace Shirahcan\AiClient\Laravel\TranslationPacks;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Shirahcan\AiClient\Laravel\DocumentLanguages\Languages;
use Shirahcan\AiClient\Laravel\Fillable\CannotDoThat;

/**
 * The answers behind ai-ui's `TranslatorPage` (1.127.0): somebody with a link and no account. Before the code they are told
 * only who asked and where the code went; nothing of the document.
 */
class TranslatorAnswers
{
    use Answering;

    public const STEP = 'translator_step';

    private const FILES = ['original', 'draft', 'statement', 'translation', 'affidavit'];

    private const MAX_KB = 15360;

    public function __construct(private TranslationPacks $packs, private PackFiles $files, private PackDoor $door, private TranslationPackHost $host) {}

    public function to(Request $request): JsonResponse|Response
    {
        $step = (string) $request->route()?->getAction(self::STEP);
        $token = (string) $request->route('token');

        return $this->said(function () use ($step, $token, $request) {
            $pack = $this->door->find($token);
            if ($step === 'code') {
                $this->door->sendCode($token);

                return $this->data(['sent_to' => self::masked($pack->translator_email), 'minutes' => PackDoor::CODE_MINUTES]);
            }
            if ($step === 'enter') {
                return $this->data(['visit' => $this->door->enter($token, (string) $request->validate(['code' => ['required', 'string', 'max:12']])['code'])]);
            }
            if (! $this->door->isOpenTo($pack, $request->header(PackDoor::VISIT_HEADER))) {
                return $step === 'show'
                    ? $this->data(['open' => false, 'asked_by' => $this->host->askedBy($pack), 'sent_to' => self::masked($pack->translator_email)])
                    : $this->refuse('Enter the code from your email to go on.', 401);
            }
            if ($step === 'file') {
                return $this->sendFile($this->files, $pack, (string) $request->route('which'), self::FILES);
            }
            $this->work($step, $pack, $request);

            return $this->show($pack->refresh());
        });
    }

    private function work(string $step, TranslationPack $pack, Request $request): void
    {
        if ($step === 'show') {
            $this->packs->opened($pack);
        } elseif ($step === 'standing') {
            $said = $request->validate(['standing' => ['required', 'string', 'max:24'], 'independent' => ['required', 'boolean']]);
            $this->packs->standing($pack, $said['standing'], (bool) $said['independent']);
        } elseif ($step === 'give') {
            $which = (string) $request->route('which');
            if (! in_array($which, ['translation', 'affidavit'], true)) {
                throw new CannotDoThat('That file is not one you can send here.');
            }
            $file = $request->validate(['file' => ['required', 'file', 'max:'.self::MAX_KB]], ['file.max' => 'That file is larger than 15 MB. Send a smaller one.'])['file'];
            $this->packs->give($pack, $which, (string) file_get_contents($file->getRealPath()), (string) $file->getClientOriginalName());
        } elseif ($step === 'answer') {
            $this->packs->answer($pack, (array) $request->validate(['answers' => ['required', 'array', 'max:40']])['answers']);
        } elseif ($step === 'finish') {
            $agreed = (string) $request->validate(['agreed_to' => ['required', 'string', 'max:500']], ['agreed_to.required' => 'Agree to sign on screen first.'])['agreed_to'];
            $this->packs->finish($pack, $agreed, ['ip' => (string) $request->ip(), 'agent' => mb_substr((string) $request->userAgent(), 0, 300)]);
        } elseif ($step === 'decline') {
            $this->packs->decline($pack, (string) ($request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? ''));
        }
    }

    private function show(TranslationPack $pack): JsonResponse
    {
        $rule = $pack->theRule();
        $waiting = $pack->status === TranslationPack::WAITING;
        $note = collect($pack->events)->where('what', 'again')->last()['note'] ?? null;

        return $this->data([
            'open' => true, 'status' => $pack->status, 'title' => $pack->title, 'asked_by' => $this->host->askedBy($pack),
            'name' => $pack->translator_name, 'message' => $pack->message, 'note' => $waiting ? $note : null,
            'from' => $pack->from_language === null ? null : Languages::name($pack->from_language), 'to' => Languages::name($pack->to_language),
            'expires_at' => $pack->expires_at?->toIso8601String(), 'standing' => $pack->standing, 'accepted' => $rule->accepted(),
            'needs_affidavit' => $pack->standing !== null && $rule->needsAffidavit($pack->standing),
            'rule' => array_diff_key($rule->toArray(), ['declaration' => 1]),
            'statement' => $pack->statement === null ? null : ['paragraphs' => $pack->statement['paragraphs'],
                'blanks' => array_map(fn ($b) => array_intersect_key($b, ['id' => 1, 'label' => 1, 'type' => 1, 'required' => 1]), $pack->statement['blanks'])],
            'answers' => (object) ($pack->answers ?? []), 'missing' => (object) ($waiting ? $this->packs->missing($pack) : []),
            'files' => (object) $this->names($pack, self::FILES),
        ]);
    }

    /** "ma***@example.org": enough to know which inbox, not enough to learn an address. */
    private static function masked(string $email): string
    {
        [$who, $where] = explode('@', $email, 2) + [1 => ''];

        return mb_substr($who, 0, 2).'***@'.$where;
    }
}
