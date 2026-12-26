<?php

namespace Shirahcan\AiClient\Laravel\PageTools;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\AiDocuments;
use Shirahcan\AiClient\DocumentToolRun;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Behind ai-ui's `PageTools` screen (1.116.0, Portify plan shared-document-tools-2-2026-12-26). The work is queued in
 * ai-service: these hand it over and say how it stands, so no request waits for it.
 *
 *   POST <prefix>/pages   files[], outputs (JSON), max_bytes?   202 {id, status}
 *   POST <prefix>/photo   file                                  202 {id, status}
 *   GET  <prefix>/{pages|photo}/{id}                            {id, status, metadata, error}
 *   GET  <prefix>/{pages|photo}/{id}/file?output=0              the PDF
 *
 * Justification for the AI call: a person brought this photo to be tidied, and one is made only when measuring cannot
 * tell where the paper is.
 */
final class PageToolsController extends Controller
{
    private const GONE = 'That is no longer here. Bring the files again.';

    private readonly AiDocuments $documents;

    public function __construct(AiClient $ai)
    {
        $this->documents = $ai->documents();
    }

    public function pages(Request $request): JsonResponse
    {
        $data = $request->validate([
            'files' => ['required', 'array', 'list', 'max:20'],
            'files.*' => ['file', 'max:15360'],
            'outputs' => ['required', 'string', 'json', 'max:100000'],
            'max_bytes' => ['nullable', 'integer', 'min:50000'],
        ], ['files.required' => 'Bring at least one file.', 'files.max' => 'Put together up to 20 files at a time.', 'files.*.max' => 'One of these files is over 15 MB.']);
        $files = array_map(fn (UploadedFile $f) => ['name' => (string) $f->getClientOriginalName(), 'bytes' => (string) $f->get()], $request->file('files'));

        return $this->start($request, fn () => $this->documents->pages($files, (array) json_decode($data['outputs'], true), isset($data['max_bytes']) ? (int) $data['max_bytes'] : null));
    }

    public function photo(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:15360']], ['file.max' => 'That photo is over 15 MB.']);
        $file = $request->file('file');

        return $this->start($request, fn () => $this->documents->tidyPhoto((string) $file->get(), (string) $file->getClientOriginalName()));
    }

    public function show(Request $request, string $tool, string $id): JsonResponse
    {
        abort_unless(PageToolRuns::isFor($id, $request->user()), 404, self::GONE);

        return $this->said(fn () => $tool === 'photo' ? $this->documents->tidyPhotoStatus($id) : $this->documents->pagesStatus($id));
    }

    public function file(Request $request, string $tool, string $id): Response
    {
        abort_unless(PageToolRuns::isFor($id, $request->user()), 404, self::GONE);
        try {
            $file = $tool === 'photo' ? $this->documents->tidyPhotoFile($id) : $this->documents->pagesFile($id, max(0, (int) $request->query('output', '0')));
        } catch (Throwable $e) {
            return $this->refused($e);
        }

        return response($file['bytes'], 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store',
            'Content-Disposition' => 'attachment; filename="'.($file['filename'] ?? 'document.pdf').'"']);
    }

    /** @param  Closure(): DocumentToolRun  $send */
    private function start(Request $request, Closure $send): JsonResponse
    {
        return $this->said(function () use ($request, $send) {
            $run = $send();
            PageToolRuns::keep($run->id, $request->user() ?? abort(401));

            return $run;
        }, 202);
    }

    /** @param  Closure(): DocumentToolRun  $ask */
    private function said(Closure $ask, int $status = 200): JsonResponse
    {
        try {
            $run = $ask();
        } catch (Throwable $e) {
            return $this->refused($e);
        }

        return response()->json(['success' => true, 'message' => 'Success', 'data' => ['id' => $run->id, 'status' => $run->status,
            'metadata' => (object) $run->metadata, 'error' => $run->isFailed() ? ($run->error ?: 'This could not be done. Try again.') : null]], $status);
    }

    private function refused(Throwable $e): JsonResponse
    {
        if ($e instanceof AiRequestRefusedException) {  // in words for the person: a signed file, too much at once
            return response()->json(['success' => false, 'message' => $e->getMessage()], in_array($e->status, [404, 409], true) ? $e->status : 422);
        }
        if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            throw $e;
        }
        report($e);

        return response()->json(['success' => false, 'message' => 'The page tools cannot be reached right now. Your files are unchanged; try again in a minute.'], 503);
    }
}
