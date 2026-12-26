<?php

namespace Shirahcan\AiClient\Laravel\TranslationPacks;

use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;
use Shirahcan\AiClient\Laravel\DocumentLanguages\Languages;
use Shirahcan\AiClient\Laravel\Fillable\AnswerSheet;
use Shirahcan\AiClient\Laravel\Fillable\CannotDoThat;
use Shirahcan\AiClient\Laravel\Fillable\Layout;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableAnswer;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableRequest;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableVersion;
use Throwable;

/**
 * A document translated by a human the application can stand on (1.127.0): asked, worked on, signed, given back.
 *
 * ⚠ OUR OWN TRANSLATION IS NEVER THE CERTIFIED ONE. It goes to the translator as a draft to work from; what comes back is
 * their file, their declaration and, where the rule asks, their affidavit. Nothing here can finish a pack without them.
 * ⚠ WHO MAY NOT TRANSLATE IS THE RULE'S, asked of the person sending it AND of the translator, and an address that
 * belongs to somebody on the application is refused whatever either of them says.
 */
final class TranslationPacks
{
    /** The one part in the declaration. */
    public const ROLE = 'translator';

    public function __construct(private readonly TranslationPackHost $host, private readonly PackFiles $files, private readonly AiClient $client) {}

    /** @return array<string, TranslationPack> the newest for each document of a subject, by the product's own key */
    public function latest(string $subjectRef): array
    {
        return TranslationPack::query()->where('subject_ref', $subjectRef)->orderBy('created_at')->orderBy('id')->get()->keyBy('document_ref')->all();
    }

    /** The rule for this subject, or null when an admin has not set one that can be used. */
    public function rule(string $subjectRef): ?TranslationRule
    {
        $rule = $this->host->rule($subjectRef);
        try {
            return $rule === null ? null : TranslationRule::fromArray($rule);
        } catch (InvalidArgumentException $e) {
            report($e);

            return null;
        }
    }

    /**
     * @param  array{bytes: string, name: string, mime: string, from: ?string, title: string}  $document
     * @param  array{name: string, email: string, to: string, message?: ?string, not_barred: bool}  $asked
     * @param  list<array{email: ?string, who: string}>  $onTheFile  everybody the rule bars whose address is known
     */
    public function ask(string $subjectRef, string $documentRef, string $by, array $document, array $asked, array $onTheFile = []): TranslationPack
    {
        $rule = $this->rule($subjectRef)
            ?? throw new CannotDoThat('The rule for who may translate has not been set up yet, so nothing can be sent. An admin can set it.');
        $to = strtolower($asked['to']);
        if (! in_array($to, $rule->languages, true)) {
            throw new CannotDoThat('It can be translated into '.implode(' or ', array_map(Languages::name(...), $rule->languages)).'.');
        }
        if ($document['from'] !== null && strtolower($document['from']) === $to) {
            throw new CannotDoThat('This document is already in '.Languages::name($to).'.');
        }
        $email = strtolower(trim($asked['email']));
        foreach ($onTheFile as $person) {
            if ($email === strtolower(trim((string) ($person['email'] ?? '')))) {
                throw new CannotDoThat("That is the address of {$person['who']}, who may not translate it. {$rule->authority} takes a translation only from somebody outside the application.");
            }
        }
        if (! $asked['not_barred']) {
            throw new CannotDoThat("{$rule->authority} does not take a translation from them. Choose somebody else.");
        }

        // Found out now, while somebody is here to read why, and not when the translator has finished.
        $pages = $this->asPages($document['bytes'], $document['name']);

        return DB::transaction(function () use ($subjectRef, $documentRef, $by, $document, $asked, $rule, $to, $email, $pages) {
            // Two people pressing at once: the second is told, never a second translator at work on one document.
            $open = TranslationPack::query()->where('subject_ref', $subjectRef)->where('document_ref', $documentRef)
                ->whereIn('status', TranslationPack::OPEN)->lockForUpdate()->first();
            if ($open !== null) {
                throw new CannotDoThat("{$open->translator_name} already has this document.");
            }
            $pack = TranslationPack::query()->create([
                'subject_ref' => $subjectRef, 'document_ref' => $documentRef, 'asked_by' => $by, 'status' => TranslationPack::PREPARING,
                'title' => mb_substr(trim($document['title']), 0, 200), 'from_language' => $document['from'], 'to_language' => $to,
                'translator_name' => mb_substr(trim($asked['name']), 0, 150), 'translator_email' => $email,
                'message' => trim((string) ($asked['message'] ?? '')) ?: null, 'rule' => $rule->toArray(), 'draft_state' => 'making',
                'files' => ['original' => $this->files->keep($document['bytes'], $document['name'], $document['mime']),
                    'pages' => $this->files->keep($pages, 'original.pdf', 'application/pdf')],
                'events' => [self::event('asked')], 'expires_at' => $this->until(),
            ] + PackDoor::newKey());
            PrepareTranslationPackJob::dispatch((string) $pack->getKey())->afterCommit();

            return $pack;
        });
    }

    /** The draft is ready, or could not be made: either way the translator is asked now. A missing draft stops nobody. */
    public function prepared(TranslationPack $pack, ?array $draft): void
    {
        $sent = $this->step($pack, [TranslationPack::PREPARING], fn (TranslationPack $p) => $p->update([
            'status' => TranslationPack::WAITING, 'draft_state' => $draft === null ? 'none' : 'ready', 'draft_id' => null,
            'files' => $p->files + ($draft === null ? [] : ['draft' => $draft]), 'events' => [...$p->events, self::event('sent')],
        ]));
        $this->tell('invite', $sent, ['link' => $this->host->url($sent->token)]);
    }

    /** The same link again, and it works for the full time from today. */
    public function remind(TranslationPack $pack): void
    {
        $sent = $this->step($pack, [TranslationPack::WAITING], fn (TranslationPack $p) => $p->update([
            'expires_at' => $this->until(), 'code_attempts' => 0, 'events' => [...$p->events, self::event('reminded')]]));
        $this->tell('reminder', $sent, ['link' => $this->host->url($sent->token)]);
    }

    /** Something has to change. Their file stays; the signature goes, because it was given for what it was then. */
    public function again(TranslationPack $pack, string $note): void
    {
        $note = trim($note);
        if ($note === '') {
            throw new CannotDoThat('Say what has to change, so they know what to do.');
        }
        $sent = $this->step($pack, [TranslationPack::RETURNED], function (TranslationPack $p) use ($note) {
            $this->files->forget($p->file('result'));
            $p->update(['status' => TranslationPack::WAITING, 'signed_at' => null, 'expires_at' => $this->until(), 'code_attempts' => 0,
                'result_sha256' => null, 'files' => array_diff_key($p->files, ['result' => 1]),
                'answers' => $this->unsigned($p), 'events' => [...$p->events, self::event('again', ['note' => $note])]]);
        });
        $this->tell('again', $sent, ['link' => $this->host->url($sent->token), 'note' => $note]);
    }

    /**
     * It goes with the application. `$use` puts the joined file where the product keeps documents, inside the same
     * change: if it throws, nothing was accepted.
     *
     * @param  Closure(string $pdf, TranslationPack $pack): void  $use
     */
    public function accept(TranslationPack $pack, Closure $use): TranslationPack
    {
        return $this->step($pack, [TranslationPack::RETURNED], function (TranslationPack $p) use ($use) {
            $pdf = $this->files->read($p->file('result'));
            if ($pdf === null || ! hash_equals((string) $p->result_sha256, hash('sha256', $pdf))) {
                throw new CannotDoThat('The translation could not be read. Nothing was changed.');
            }
            $use($pdf, $p);
            $p->update(['status' => TranslationPack::ACCEPTED, 'ended_at' => now(), 'events' => [...$p->events, self::event('accepted')]]);
        });
    }

    public function cancel(TranslationPack $pack): void
    {
        $told = false;
        $done = $this->step($pack, TranslationPack::OPEN, function (TranslationPack $p) use (&$told) {
            $told = $p->status === TranslationPack::WAITING;
            $p->update(['status' => TranslationPack::CANCELLED, 'ended_at' => now(), 'events' => [...$p->events, self::event('cancelled')]]);
        });
        if ($told) {
            $this->tell('cancelled', $done);
        }
    }

    // What the translator does. The door has already said it is them.

    public function opened(TranslationPack $pack): void
    {
        if ($pack->status === TranslationPack::WAITING && ! in_array('opened', array_column($pack->events ?? [], 'what'), true)) {
            $this->step($pack, [TranslationPack::WAITING], fn (TranslationPack $p) => $p->update(['events' => [...$p->events, self::event('opened')]]));
        }
    }

    /** What kind of translator they are; it decides what they declare, so the declaration is made here. */
    public function standing(TranslationPack $pack, string $standing, bool $independent): void
    {
        $rule = $pack->theRule();
        if (! $independent) {
            $this->decline($pack, "They said they are one of the people {$rule->authority} does not take a translation from.");

            return;
        }
        if (! in_array($standing, $rule->accepted(), true)) {
            throw new CannotDoThat("{$rule->authority} does not take a translation from this kind of translator.");
        }
        if ($pack->standing === $standing && $pack->statement !== null) {
            return;
        }
        $asked = self::statementFor($pack, $rule, $standing);
        $made = $this->client->documents()->statement($asked);
        $layout = Layout::checked($made['pages'], [['key' => self::ROLE, 'name' => $pack->translator_name]], $made['blanks']);
        $file = $this->files->keep($made['pdf'], 'declaration.pdf', 'application/pdf');
        $this->step($pack, [TranslationPack::WAITING], function (TranslationPack $p) use ($standing, $layout, $file, $asked) {
            $this->files->forget($p->file('statement'));
            $p->update(['standing' => $standing, 'statement' => ['paragraphs' => $asked['paragraphs'], 'pages' => $layout['pages'], 'blanks' => $layout['blanks']],
                'answers' => ['name' => $p->translator_name], 'files' => ['statement' => $file] + $p->files]);
        });
    }

    /** @param  'translation'|'affidavit'  $which */
    public function give(TranslationPack $pack, string $which, string $bytes, string $name): void
    {
        $mime = match (true) {
            str_starts_with($bytes, '%PDF-') => 'application/pdf',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG") => 'image/png',
            default => throw new CannotDoThat($which === 'translation'
                ? 'Send the translation as a PDF or a photo, with your stamp and signature on it. A Word file has neither.'
                : 'Send the affidavit as a PDF or a photo.'),
        };
        $this->asPages($bytes, $name); // locked or damaged: said now, to the person who can send another
        $file = $this->files->keep($bytes, $name, $mime);
        $this->step($pack, [TranslationPack::WAITING], function (TranslationPack $p) use ($which, $file) {
            $this->files->forget($p->file($which));
            // A signature was given for the file it was given for.
            $p->update(['files' => [$which => $file] + $p->files, 'answers' => $which === 'translation' ? $this->unsigned($p) : $p->answers]);
        });
    }

    /** @param  array<string, mixed>  $values  blank id => value; null clears it */
    public function answer(TranslationPack $pack, array $values): void
    {
        $this->step($pack, [TranslationPack::WAITING], function (TranslationPack $p) use ($values) {
            $blanks = array_column($p->statement['blanks'] ?? [], null, 'id');
            $answers = $p->answers ?? [];
            foreach ($values as $id => $value) {
                if (! isset($blanks[$id])) {
                    throw new CannotDoThat('That is not in this declaration.');
                }
                if (($fault = AnswerSheet::fault($blanks[$id], $value)) !== null) {
                    throw new CannotDoThat($fault, [$id => $fault]);
                }
                $answers[$id] = $value === '' ? null : $value;
            }
            $p->update(['answers' => array_filter($answers, fn ($v) => $v !== null)]);
        });
    }

    /** What still stands between them and finishing, in words; empty when they may. */
    public function missing(TranslationPack $pack): array
    {
        $rule = $pack->theRule();
        if ($pack->standing === null) {
            return ['standing' => 'Say what kind of translator you are.'];
        }

        return array_filter([
            'translation' => $pack->file('translation') === null ? 'Add your translation.' : null,
            'affidavit' => $rule->needsAffidavit($pack->standing) && $pack->file('affidavit') === null ? 'Add your affidavit.' : null,
        ]) + self::sheet($pack)->missing(self::ROLE);
    }

    /** @param  array{ip?: string, agent?: string}  $from */
    public function finish(TranslationPack $pack, string $agreedTo, array $from = []): void
    {
        $this->step($pack, [TranslationPack::WAITING], function (TranslationPack $p) use ($agreedTo, $from) {
            $missing = $this->missing($p);
            if ($missing !== []) {
                throw new CannotDoThat(implode(' ', $missing), $missing);
            }
            $p->update(['status' => TranslationPack::JOINING, 'signed_at' => now(),
                'events' => [...$p->events, self::event('signed', ['agreed_to' => $agreedTo] + $from)]]);
            JoinTranslationPackJob::dispatch((string) $p->getKey())->afterCommit();
        });
    }

    public function decline(TranslationPack $pack, string $reason): void
    {
        $done = $this->step($pack, [TranslationPack::WAITING], fn (TranslationPack $p) => $p->update(['status' => TranslationPack::DECLINED,
            'ended_at' => now(), 'events' => [...$p->events, self::event('declined', ['reason' => mb_substr(trim($reason), 0, 500)])]]));
        $this->tell('declined', $done, ['reason' => mb_substr(trim($reason), 0, 500)]);
    }

    /** @param  string  $pdf  everything as one, from {@see JoinTranslationPackJob} */
    public function joined(TranslationPack $pack, string $pdf): void
    {
        $result = $this->files->keep($pdf, $pack->title.' - translation.pdf', 'application/pdf');
        $done = $this->step($pack, [TranslationPack::JOINING], fn (TranslationPack $p) => $p->update(['status' => TranslationPack::RETURNED,
            'files' => ['result' => $result] + $p->files, 'result_sha256' => hash('sha256', $pdf),
            'events' => [...$p->events, self::event('returned')]]));
        $this->tell('returned', $done);
    }

    /**
     * What nobody needs any more: a pack that came to nothing keeps what happened and loses its files after `$days`, and
     * one whose link ran out that long ago is closed first. ⚠ An ACCEPTED pack is kept whole for as long as its document
     * is: the translator's own file, stamp and digital signature are the proof behind what was sent. Returns how many.
     */
    public function purge(int $days = 30): int
    {
        $old = now()->subDays(max(1, $days));
        TranslationPack::query()->where('status', TranslationPack::WAITING)->where('expires_at', '<', $old)->eachById(fn (TranslationPack $p) => $p->update([
            'status' => TranslationPack::CANCELLED, 'ended_at' => $p->expires_at, 'events' => [...$p->events, self::event('ran_out')]]));
        $n = 0;
        TranslationPack::query()->whereNull('purged_at')->whereIn('status', [TranslationPack::CANCELLED, TranslationPack::DECLINED])->where('ended_at', '<', $old)
            ->eachById(function (TranslationPack $p) use (&$n) {
                array_map($this->files->forget(...), array_values($p->files ?? []));
                $p->update(['files' => [], 'answers' => null, 'purged_at' => now()]);
                $n++;
            });

        return $n;
    }

    /** The document it was about is gone, so the translator is told to stop and every file goes. */
    public function forget(string $subjectRef, string $documentRef): void
    {
        TranslationPack::query()->where('subject_ref', $subjectRef)->where('document_ref', $documentRef)->each(function (TranslationPack $p) {
            if ($p->isOpen()) {
                $this->cancel($p);
            }
            array_map($this->files->forget(...), array_values($p->files ?? []));
            $p->delete();
        });
    }

    /** The declaration's answers under the shared rules, with no request of their own behind them. */
    public static function sheet(TranslationPack $pack): AnswerSheet
    {
        $request = (new FillableRequest)->setRelation('version', new FillableVersion(['blanks' => $pack->statement['blanks'] ?? []]));
        $answers = collect($pack->answers ?? [])->map(fn ($value, $id) => new FillableAnswer(
            ['blank_id' => (string) $id, 'value' => $value, 'source' => FillableAnswer::PERSON]))->values();

        return new AnswerSheet($request, $answers);
    }

    /** @return array<string, mixed> for `AiDocuments::statement` */
    private static function statementFor(TranslationPack $pack, TranslationRule $rule, string $standing): array
    {
        // A signed statement names the language. When nobody told us which it is, the translator says it.
        $known = $pack->from_language === null ? null : Languages::name($pack->from_language);
        $names = ['{document}' => $pack->title, '{from}' => $known ?? 'the language named below',
            '{to}' => Languages::name($pack->to_language)];
        $field = fn (string $id, string $label, string $type = 'text', bool $required = true) => ['id' => $id, 'label' => $label, 'type' => $type,
            'required' => $required, 'role' => self::ROLE];
        $certified = $standing !== 'not_certified';

        return [
            'title' => "Translator's declaration",
            'paragraphs' => array_map(fn (string $p) => strtr($p, $names), $rule->declaration),
            'fields' => array_values(array_filter([
                $field('name', 'Full name'),
                $known === null ? $field('from_language', 'Language of the document') : null,
                $certified ? $field('association', 'Professional association of translators') : null,
                $certified ? $field('member_number', 'Membership or certification number') : null,
                $field('contact', 'Phone number or email address'),
                $field('fluent', 'I am fluent in '.($known ?? 'the language of the document').' and '.$names['{to}'].'.', 'checkbox'),
                $field('accurate', 'My translation is complete and accurate, and includes every stamp and seal on the document.', 'checkbox'),
                $field('independent', 'I am not any of these: '.implode(', ', array_column($rule->barred, 'label')).'.', 'checkbox'),
                $certified ? $field('stamped', 'My seal or stamp, showing my membership number, is on the translation.', 'checkbox')
                    : null,
                $rule->needsAffidavit($standing) ? $field('sworn', 'My affidavit about this translation comes with it.', 'checkbox') : null,
                $field('signature', 'Signature', 'signature'),
                $field('signed_on', 'Date', 'date'),
            ])),
            'footer' => "{$rule->authority}: {$rule->sourceUrl} (read {$rule->readOn})",
        ];
    }

    /** The file as PDF pages, or the reason it has none. An Office file is laid out first. */
    private function asPages(string $bytes, string $name): string
    {
        try {
            $documents = $this->client->documents();
            $isPages = str_starts_with(ltrim(substr($bytes, 0, 32)), '%PDF-') || @getimagesizefromstring($bytes) !== false;

            return $documents->whole([['name' => $name, 'bytes' => $isPages ? $bytes : $documents->asPdf($bytes, $name)]])->pdf;
        } catch (AiRequestRefusedException $e) {
            throw new CannotDoThat($e->getMessage());
        }
    }

    private function unsigned(TranslationPack $pack): ?array
    {
        return $pack->answers === null ? null : array_diff_key($pack->answers, ['signature' => 1, 'signed_on' => 1]);
    }

    private function until(): \Carbon\CarbonInterface
    {
        return now()->addDays(max(1, (int) config('ai-client.translation_packs.link_days', 30)));
    }

    /** @return array<string, mixed> */
    private static function event(string $what, array $with = []): array
    {
        return ['what' => $what, 'at' => now('UTC')->toIso8601String()] + $with;
    }

    /** @param  array<string, string>  $with */
    private function tell(string $what, TranslationPack $pack, array $with = []): void
    {
        DB::afterCommit(function () use ($what, $pack, $with) {
            try {
                $this->host->tell($what, $pack, $with);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * @param  list<string>  $from
     * @param  Closure(TranslationPack): mixed  $do
     */
    private function step(TranslationPack $pack, array $from, Closure $do): TranslationPack
    {
        return DB::transaction(function () use ($pack, $from, $do) {
            $row = TranslationPack::query()->whereKey($pack->getKey())->lockForUpdate()->firstOrFail();
            if (! in_array($row->status, $from, true)) {
                throw new CannotDoThat(match ($row->status) {
                    TranslationPack::PREPARING => 'This is still being prepared. Try again in a minute.',
                    TranslationPack::WAITING => 'This is with the translator now.',
                    TranslationPack::JOINING => 'The translator has finished, and the files are being put together.',
                    TranslationPack::RETURNED => 'The translator has already sent this back.',
                    TranslationPack::ACCEPTED => 'This translation was already accepted.',
                    TranslationPack::DECLINED => 'The translator said no to this one.',
                    default => 'This translation is no longer needed.',
                });
            }
            $do($row);

            return $row->refresh();
        });
    }
}
