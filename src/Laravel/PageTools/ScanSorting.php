<?php

namespace Shirahcan\AiClient\Laravel\PageTools;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\Exceptions\AiPausedException;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;
use Shirahcan\AiClient\SortedScan;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Behind the "Sort into documents" of ai-ui's `PageTools` (1.124.0, Portify plan shared-document-tools-2-2026-12-26, 06).
 *
 *   POST <prefix>        file (PDF)   202 the state      GET <prefix>/{id}   the state
 *
 * A product that waits for certain papers adds one route of its own, so the answer can say which of them each document is:
 *
 *   return ScanSorting::answer(fn () => $sorting->start($user, $pdf, $name, expected: $labels, people: $names), 202);
 *
 * ⚠ YOU CHECK THE FILE AND THE LIST ARE THEIRS BEFORE start(). The answer opens only for the person who asked.
 * Justification for the AI calls: a person brought this scan and asked for it to be sorted.
 */
final class ScanSorting extends Controller
{
    public function __construct(private readonly AiClient $client) {}

    /**
     * @param  list<string>  $expected  the papers waited for, in the words the person knows them by, up to 100
     * @param  list<string>  $people  whose they may be, up to 20
     * @param  list<?string>  $about  what each of `$expected` asks for, in the same order (1.130.0)
     * @return array{id: string, status: string, step: int, steps: int, pages: int, error: ?string, documents: ?list<array<string, mixed>>}
     */
    public function start(Authenticatable $person, string $pdf, string $name, array $expected = [], array $people = [], array $about = []): array
    {
        $run = $this->client->documents()->sortScan($pdf, $name, $expected, $people, $about);
        PageToolRuns::keep($run->id, $person);

        return self::told($run);
    }

    /** @return array{id: string, status: string, step: int, steps: int, pages: int, error: ?string, documents: ?list<array<string, mixed>>} */
    public function state(?Authenticatable $person, string $id): array
    {
        if (! PageToolRuns::isFor($id, $person)) {
            throw new NotFoundHttpException('That is no longer here. Bring the scan again.');
        }

        return self::told($this->client->documents()->sortScanStatus($id));
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:15360']], ['file.required' => 'Bring a scan first.', 'file.max' => 'That scan is over 15 MB.']);
        $file = $request->file('file');

        return self::answer(fn () => $this->start($request->user() ?? abort(401), (string) $file->get(), (string) $file->getClientOriginalName()), 202);
    }

    public function show(Request $request, string $scan): JsonResponse
    {
        return self::answer(fn () => $this->state($request->user(), $scan));
    }

    /** @param  Closure(): array<string, mixed>  $ask */
    public static function answer(Closure $ask, int $status = 200, string $sorry = 'This scan cannot be sorted right now. It is unchanged, and you can still split it yourself.'): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'message' => 'Success', 'data' => $ask()], $status);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (AiRequestRefusedException $e) {  // in words for the person: not a PDF, no longer kept
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->status === 404 ? 404 : 422);
        } catch (Throwable $e) {
            if (! $e instanceof AiPausedException) {  // the product's own choice, not a fault
                report($e);
            }

            return response()->json(['success' => false, 'message' => $sorry], 503);
        }
    }

    private static function told(SortedScan $run): array
    {
        return ['id' => $run->id, 'status' => $run->status, 'step' => (int) ($run->metadata['steps_done'] ?? 0), 'steps' => (int) ($run->metadata['steps'] ?? 0),
            'pages' => (int) ($run->metadata['total'] ?? 0), 'error' => $run->error, 'documents' => $run->isReady() ? $run->documents : null];
    }
}
