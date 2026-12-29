<?php

namespace Shirahcan\AiClient\Laravel\BulkLetters;

use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;
use Shirahcan\AiClient\Exceptions\AiUnavailableException;
use Shirahcan\AiClient\Laravel\Fillable\CannotDoThat;

/** The answers behind ai-ui's `BulkLetter` screens (1.132.0). Mounted by {@see BulkLetterRoutes}. */
class BulkLetterAnswers
{
    public const STEP = 'bulk_letter_step';

    public function __construct(private readonly BulkLetters $letters, private readonly BulkLetterHost $host, private readonly BulkLetterRest $rest) {}

    /** ⚠ Call it only once the product has checked that this person may work here. */
    public function to(Request $request, string $subjectRef, string $askedBy): JsonResponse|Response
    {
        $step = (string) $request->route()?->getAction(self::STEP);

        return $this->said(function () use ($step, $request, $subjectRef, $askedBy) {
            if ($step === 'index') {
                return $this->data(['letters' => $this->index($subjectRef, $askedBy)]);
            }
            if ($step === 'offered') {
                return $this->data(['templates' => $this->host->templates($subjectRef, $askedBy), 'people' => count($this->host->people($subjectRef))]);
            }
            if ($step === 'start') {
                $asked = $request->validate(['template' => ['required', 'string', 'max:100']]);
                $named = array_column($this->host->templates($subjectRef, $askedBy), 'name', 'id')[$asked['template']] ?? null;

                return $named === null ? $this->refuse('That template is not available here.', 404)
                    : $this->data(['letter' => $this->show($this->letters->start($subjectRef, $askedBy, $asked['template'], $named))], 201);
            }
            $letter = $this->letters->on($subjectRef, $askedBy)->findOrFail($request->route('letter'));
            if ($step === 'look') {
                return new Response($this->letters->look($letter, $letter->people()->findOrFail($request->route('person'))), 200,
                    ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
            }
            if ($step === 'rest') {
                return $this->data(['letter' => $this->show($this->rest->of($letter, $askedBy))], 201);
            }
            match ($step) {
                'show' => $this->letters->takeSheet($letter),
                'keep' => $this->keep($request, $letter),
                'sheet' => $this->sheet($request, $letter),
                'send' => $this->letters->send($letter, (int) $request->validate(['people' => ['required', 'integer', 'min:1']])['people'],
                    ['ip' => (string) $request->ip(), 'agent' => (string) $request->userAgent()]),
                'cancel' => $this->letters->cancel($letter),
                'again' => $this->letters->again($letter),
                'drop' => $this->letters->drop($letter),
                default => throw new CannotDoThat('That cannot be done here.'),
            };

            return $this->data($step === 'drop' ? [] : ['letter' => $this->show($letter->refresh())]);
        });
    }

    private function keep(Request $request, BulkLetter $letter): void
    {
        $asked = $request->validate([
            'title' => ['sometimes', 'string', 'max:200'],
            'choose' => ['sometimes', 'array', 'max:'.BulkLetters::MOST_PEOPLE], 'choose.*' => ['string', 'max:150'],
            'from' => ['sometimes', 'array'], 'from.*' => ['nullable', 'array'],
            'from.*.columns' => ['sometimes', 'array', 'max:3'], 'from.*.columns.*' => ['integer'], 'from.*.each' => ['sometimes', 'boolean'], 'from.*.same' => ['nullable'],
            'name' => ['nullable', 'array'], 'name.columns' => ['sometimes', 'array', 'max:3'], 'name.columns.*' => ['integer'],
            'email' => ['nullable', 'array'], 'email.columns' => ['sometimes', 'array', 'max:3'], 'email.columns.*' => ['integer'],
            'dates' => ['sometimes', 'array'], 'dates.*' => ['in:dmy,mdy'],
            'roles' => ['sometimes', 'array'], 'roles.*.is' => ['nullable', 'in:me,each,other'],
            'roles.*.name' => ['nullable', 'string', 'max:120'], 'roles.*.email' => ['nullable', 'string', 'max:254'],
            'sign' => ['sometimes', 'boolean'], 'message' => ['nullable', 'string', 'max:1000'], 'last_day' => ['nullable', 'date_format:Y-m-d', 'after:today', 'before:+1 year'],
            'people' => ['sometimes', 'array', 'max:'.BulkLetters::MOST_PEOPLE], 'people.*.included' => ['sometimes', 'boolean'], 'people.*.typed' => ['sometimes', 'array'],
        ], ['choose.max' => 'Up to '.BulkLetters::MOST_PEOPLE.' people can be sent a letter at a time.',
            'last_day.after' => 'The last day to sign must be after today.', 'last_day.before' => 'The last day to sign must be within a year.']);
        if (isset($asked['choose'])) {
            $this->letters->choose($letter, $asked['choose']);
        }
        unset($asked['choose']);
        if ($asked !== []) {
            // Laravel turns an emptied text box into null, and here null means "back to where it came from": read as sent.
            $sent = (array) json_decode($request->getContent(), true);
            foreach ($asked['people'] ?? [] as $id => $person) {
                $asked['people'][$id]['typed'] = $sent['people'][$id]['typed'] ?? $person['typed'] ?? [];
            }
            $this->letters->keep($letter, $asked);
        }
    }

    private function sheet(Request $request, BulkLetter $letter): void
    {
        $file = $request->validate(['file' => ['required', 'file', 'max:5120']], ['file.max' => 'A spreadsheet can be up to 5 MB.'])['file'];
        $name = $file->getClientOriginalName() ?: 'people.csv';
        if (preg_match('/\.(xlsx|csv)$/i', $name) !== 1) {
            throw new CannotDoThat('Choose an Excel file (.xlsx) or a CSV. In Google Sheets: File, Download, Microsoft Excel.');
        }
        $this->letters->sheet($letter, (string) file_get_contents($file->getRealPath()), $name);
    }

    /** @return list<array<string, mixed>> newest first */
    private function index(string $subjectRef, string $askedBy): array
    {
        $letters = $this->letters->on($subjectRef, $askedBy)->latest()->limit(50)->get();
        $counts = BulkLetterPerson::query()->whereIn('ai_bulk_letter_people.letter_id', $letters->modelKeys())
            ->leftJoin('fillable_requests', 'fillable_requests.id', '=', 'ai_bulk_letter_people.request_id')
            ->groupBy('letter_id', 'ai_bulk_letter_people.status', 'fillable_requests.status')
            ->selectRaw('letter_id, ai_bulk_letter_people.status as status, fillable_requests.status as document, count(*) as many')->toBase()->get()->groupBy('letter_id');

        return $letters->map(fn (BulkLetter $letter) => $letter->only(['id', 'title', 'status']) + [
            'sent_at' => $letter->sent_at?->toIso8601String(), 'created_at' => $letter->created_at?->toIso8601String(),
        ] + $this->counts($counts[$letter->getKey()] ?? new Collection))->all();
    }

    /** @return array{people: int, sent: int, waiting: int, failed: int, finished: int} */
    private function counts(Collection $rows): array
    {
        $of = fn (string $status) => (int) $rows->where('status', $status)->sum('many');

        return ['people' => (int) $rows->sum('many'), 'sent' => $of(BulkLetterPerson::SENT), 'waiting' => $of(BulkLetterPerson::WAITING),
            'failed' => $of(BulkLetterPerson::FAILED), 'finished' => (int) $rows->whereIn('document', ['sealing', 'completed'])->sum('many')];
    }

    /** @return array<string, mixed> */
    private function show(BulkLetter $letter): array
    {
        $said = $letter->only(['id', 'title', 'status']) + ['sent_at' => $letter->sent_at?->toIso8601String(),
            'message' => $letter->set('message'), 'last_day' => $letter->set('last_day'), 'parts' => $this->parts($letter)];
        $people = $letter->people()->with('request:id,status')->get();
        if ($letter->status !== BulkLetter::DRAFT) {
            $later = $this->rest->letterOf($letter);

            // `later`: where those left out were carried over to. `may_send_rest`: what they were to get is still here.
            return $said + ['later' => $later?->only(['id', 'status']), 'may_send_rest' => $later === null && $letter->emptied_at === null, 'people' => $people->map(fn (BulkLetterPerson $p) => [
                'id' => $p->id, 'name' => $p->ready['name'] ?? '', 'email' => $p->ready['email'] ?? '', 'status' => $p->status, 'problem' => $p->problem,
                'document' => $p->request_id, 'document_status' => $p->request?->status,
            ])->all()];
        }
        $filling = $this->letters->filling($letter);
        $sheet = $letter->set('sheet');
        $from = $letter->set('from', []) ?? [];
        $made = $people->map(fn (BulkLetterPerson $p) => $filling->of($p));
        $before = $this->before($letter, $made->pluck('email')->all());
        $first = [];

        return $said + [
            'source' => $letter->set('source'), 'may_sign' => $this->letters->maySign($letter), 'sign' => (bool) $letter->set('sign'), 'sign_words' => BulkLetters::SIGN_WORDS,
            'most' => BulkLetters::MOST_PEOPLE,
            'offered' => $this->host->people($letter->subject_ref),
            'sheet' => $sheet === null ? null : ['file' => $sheet['file'], 'status' => $sheet['status'], 'problem' => $sheet['problem'] ?? null, 'left_out' => $sheet['left_out'] ?? 0,
                'columns' => array_map(fn (array $c, int $n) => $c + ['example' => (string) ($people->first(fn ($p) => ($p->cells[$n] ?? '') !== '')?->cells[$n] ?? ''),
                    'ask_order' => $filling->mustAskOrder($n)], $sheet['columns'] ?? [], array_keys($sheet['columns'] ?? []))],
            'name' => $letter->set('name'), 'email' => $letter->set('email'), 'dates' => (object) ($letter->set('dates') ?? []),
            'blanks' => array_map(fn (array $b) => array_intersect_key($b, array_flip(['id', 'type', 'label', 'options', 'role', 'group', 'group_label']))
                + ['required' => (bool) ($b['required'] ?? false), 'from' => $from[$b['id']] ?? null, 'known' => $filling->known((string) $b['id'])], $this->letters->asked($letter)),
            'people' => $people->map(function (BulkLetterPerson $p, int $i) use ($made, $before, &$first) {
                $one = $made[$i];
                $twice = $one['email'] !== '' && $p->included ? ($first[$one['email']] ?? null) : null;
                if ($p->included) {
                    $first[$one['email']] ??= $p->position;
                }

                return ['id' => $p->id, 'ref' => $p->person_ref, 'position' => $p->position, 'included' => $p->included, 'name' => $one['name'], 'email' => $one['email'],
                    'answers' => (object) $one['answers'], 'typed' => array_map(strval(...), array_keys($p->typed ?? [])), 'lacks' => (object) $one['lacks'],
                    'twice' => $twice, 'before' => $before[$one['email']] ?? null];
            })->all(),
        ];
    }

    /** @return list<array<string, mixed>> who does what in the document */
    private function parts(BulkLetter $letter): array
    {
        $names = array_column($letter->version->roles, 'name', 'key');

        return array_map(function (string $key) use ($letter, $names) {
            $role = $letter->set('roles', [])[$key] ?? ['is' => null];

            return ['key' => $key, 'name' => $names[$key], 'is' => $role['is'],
                'signs' => (bool) array_filter($letter->version->blanks, fn (array $b) => ($b['role'] ?? null) === $key && $b['type'] === 'signature'),
                'other' => $role['is'] === 'other' ? ['name' => $role['name'], 'email' => $role['email']] : null];
        }, $letter->parts());
    }

    /**
     * Who was sent this document here before, and when, so a second letter is chosen and not an accident.
     *
     * @param  list<string>  $emails
     * @return array<string, string>
     */
    private function before(BulkLetter $letter, array $emails): array
    {
        $keys = [];
        foreach (array_unique(array_filter($emails)) as $email) {
            $keys[BulkLetterPerson::keyOf($email)] = $email;
        }
        $sent = BulkLetterPerson::query()->whereIn('email_key', array_keys($keys))->where('status', BulkLetterPerson::SENT)
            ->whereHas('letter', fn ($q) => $q->where('subject_ref', $letter->subject_ref)
                ->whereIn('version_id', $letter->version->template->versions()->select('id')))->orderBy('sent_at')->get(['email_key', 'sent_at']);

        return $sent->mapWithKeys(fn (BulkLetterPerson $p) => [$keys[$p->email_key] => $p->sent_at->toIso8601String()])->all();
    }

    private function said(Closure $do): JsonResponse|Response
    {
        try {
            return $do();
        } catch (CannotDoThat $e) {
            return $this->refuse($e->getMessage(), 422, $e->missing);
        } catch (ModelNotFoundException) {
            return $this->refuse('This letter is not here.', 404);
        } catch (AiRequestRefusedException|AiUnavailableException $e) {
            report($e);

            return $this->refuse('This could not be done just now. Nothing was changed; try again in a minute.', 503);
        }
    }

    /** @param  array<string, string>  $missing */
    private function refuse(string $message, int $status, array $missing = []): JsonResponse
    {
        return new JsonResponse(['success' => false, 'message' => $message] + ($missing === [] ? [] : ['missing' => $missing]), $status);
    }

    /** @param  array<string, mixed>  $data */
    private function data(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse(['success' => true, 'data' => $data], $status, ['Cache-Control' => 'no-store, private']);
    }
}
