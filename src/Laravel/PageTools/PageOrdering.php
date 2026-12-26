<?php

namespace Shirahcan\AiClient\Laravel\PageTools;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\DocumentToolRun;
use Shirahcan\AiClient\OrderedPages;

/**
 * Behind the "Put these in order" of ai-ui's `PageTools` (1.129.0, Portify plan shared-document-tools-2-2026-12-26, 01b).
 *
 *   POST <prefix>   files[], pages (JSON)   202 the state      GET <prefix>/{id}   the state
 *
 * The answer opens only for the person who asked, and it only proposes: they see every page before a PDF is made.
 * Justification for the AI calls: a person brought these pages and asked for them to be put in order.
 */
final class PageOrdering extends Controller
{
    public const SORRY = 'These pages cannot be put in order right now. They are as you left them, and you can still move them yourself.';

    public function __construct(private readonly AiClient $client) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'files' => ['required', 'array', 'list', 'max:20'],
            'files.*' => ['file', 'max:15360'],
            'pages' => ['required', 'string', 'json', 'max:20000'],
        ], ['files.required' => 'Bring the pages first.', 'files.max' => 'Put pages of up to 20 files in order at a time.', 'files.*.max' => 'One of these files is over 15 MB.']);
        $files = array_map(fn (UploadedFile $f) => ['name' => (string) $f->getClientOriginalName(), 'bytes' => (string) $f->get()], $request->file('files'));

        return ScanSorting::answer(function () use ($request, $files, $data) {
            $person = $request->user() ?? abort(401);
            $run = $this->client->documents()->orderPages($files, (array) json_decode($data['pages'], true));
            PageToolRuns::keep($run->id, $person);

            return self::told($run);
        }, 202, self::SORRY);
    }

    public function show(Request $request, string $order): JsonResponse
    {
        abort_unless(PageToolRuns::isFor($order, $request->user()), 404, 'That is no longer here. Ask again.');

        return ScanSorting::answer(fn () => self::told($this->client->documents()->orderPagesStatus($order)), 200, self::SORRY);
    }

    /** @return array{id: string, status: string, step: int, steps: int, error: ?string, sure: ?string, pages: ?list<array{page: int, turn: int, blank: bool, seen: bool}>} */
    private static function told(OrderedPages $run): array
    {
        return ['id' => $run->id, 'status' => $run->status, 'step' => (int) ($run->metadata['steps_done'] ?? 0), 'steps' => (int) ($run->metadata['steps'] ?? 0),
            'error' => $run->status === DocumentToolRun::FAILED ? ($run->error ?: self::SORRY) : null,
            'sure' => $run->isReady() ? $run->sure : null, 'pages' => $run->isReady() ? $run->pages : null];
    }
}
