<?php

namespace Shirahcan\AiClient\Laravel\Documents;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response as Page;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\Exceptions\AiUnavailableException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Look at a Word, Excel or PowerPoint file as pages, in the browser (1.111.0; Portify plan document-views-and-forms).
 *
 * Put it on the routes that serve files. A page asks for the SAME address with the header `X-View-As: pdf` (or
 * `?view_as=pdf` for a plain link). The controller answers as it always does, with its own permission rule, and only
 * then is what it answered laid out: nobody can see a file this way that they could not already download.
 *
 * A file that is not an Office file, or cannot be laid out, comes back exactly as it was. `X-View-As` on the answer
 * says which: `pdf`, or `original` when it was asked for and could not be done.
 */
class ViewAsPdf
{
    /** The service refuses more than this. */
    private const MAX_BYTES = 15 * 1024 * 1024;

    private const KINDS = [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'docm' => 'application/vnd.ms-word.document.macroenabled.12',
        'dotx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.template',
        'doc' => 'application/msword',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'rtf' => 'application/rtf',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xlsm' => 'application/vnd.ms-excel.sheet.macroenabled.12',
        'xls' => 'application/vnd.ms-excel',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'csv' => 'text/csv',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'pptm' => 'application/vnd.ms-powerpoint.presentation.macroenabled.12',
        'ppt' => 'application/vnd.ms-powerpoint',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $asked = strtolower((string) ($request->headers->get('X-View-As') ?? $request->query('view_as', ''))) === 'pdf';
        if (! $asked || ! $request->isMethod('GET') || $response->getStatusCode() !== 200 || ! $this->offered($request)) {
            return $response;
        }
        $name = $this->filename($response, $request);
        $kind = $this->kind($response, $name);
        if ($kind === null) {
            return $response;
        }
        if ((int) $response->headers->get('Content-Length', '0') > self::MAX_BYTES) {
            return $this->original($response);
        }
        [$bytes, $response] = $this->read($response);
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return $this->original($response);
        }
        try {
            $pdf = $this->laidOut($bytes, $kind);
        } catch (Throwable $e) {
            if (! $e instanceof AiUnavailableException) {
                report($e);
            }

            return $this->original($response);
        }

        return $this->page($response, $pdf, $name);
    }

    /** Override to put it behind the product's own switch. */
    protected function offered(Request $request): bool
    {
        return true;
    }

    /** How long a layout is kept, in seconds. It is encrypted, and found only by the file's own content. */
    protected function keptFor(): int
    {
        return 6 * 3600;
    }

    protected function laidOut(string $bytes, string $kind): string
    {
        $key = 'ai-view-as-pdf:1:'.$kind.':'.hash('sha256', $bytes);
        try {
            $kept = Cache::get($key);
            if (is_string($kept)) {
                return (string) base64_decode(Crypt::decryptString($kept));
            }
        } catch (Throwable) {
            // A cache that is down or was encrypted under another key costs one more layout, never the view.
        }
        $pdf = app(AiClient::class)->documents()->asPdf($bytes, "document.{$kind}");  // the person's file name stays here
        try {
            if (strlen($pdf) <= 5 * 1024 * 1024) {
                Cache::put($key, Crypt::encryptString(base64_encode($pdf)), $this->keptFor());
            }
        } catch (Throwable) {
            // As above.
        }

        return $pdf;
    }

    private function kind(Response $response, string $name): ?string
    {
        $mime = strtolower(trim(explode(';', (string) $response->headers->get('Content-Type'))[0]));
        if ($mime === 'text/rtf') {
            return 'rtf';
        }
        $byMime = array_search($mime, self::KINDS, true);
        $named = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        // An old Office file or a bare zip is often served under a vague type: then its name says what it is.
        $vague = in_array($mime, ['', 'application/octet-stream', 'application/zip', 'application/x-ole-storage', 'application/cdfv2', 'text/plain'], true);

        return $byMime !== false ? $byMime : ($vague && isset(self::KINDS[$named]) ? $named : null);
    }

    private function filename(Response $response, Request $request): string
    {
        $said = (string) $response->headers->get('Content-Disposition');
        if (preg_match("/filename\\*=utf-8''([^;]+)/i", $said, $m) === 1) {
            return rawurldecode(trim($m[1]));
        }
        if (preg_match('/filename="?([^";]+)"?/i', $said, $m) === 1) {
            return trim($m[1]);
        }

        return $response instanceof BinaryFileResponse ? $response->getFile()->getFilename() : basename($request->path());
    }

    /** @return array{0: string, 1: Response} the bytes, and an answer that can still be sent (a stream runs only once) */
    private function read(Response $response): array
    {
        if ($response instanceof BinaryFileResponse) {
            return $response->getFile()->getSize() > self::MAX_BYTES ? ['', $response] : [(string) file_get_contents($response->getFile()->getPathname()), $response];
        }
        if (! $response instanceof StreamedResponse) {
            return [(string) $response->getContent(), $response];
        }
        $bytes = '';
        ob_start(function (string $part) use (&$bytes): string {  // collected as it comes, even past a flush
            $bytes .= $part;

            return '';
        }, 65536);
        try {
            $response->sendContent();
        } finally {
            ob_end_clean();
        }
        $whole = new Page($bytes, 200);
        $whole->headers->replace($response->headers->all());

        return [$bytes, $whole];
    }

    private function original(Response $response): Response
    {
        $response->headers->set('X-View-As', 'original');

        return $response;
    }

    private function page(Response $from, string $pdf, string $name): Response
    {
        $title = (pathinfo($name, PATHINFO_FILENAME) ?: 'document').'.pdf';
        $plain = trim((string) preg_replace('/[^A-Za-z0-9 ._()-]+/', '_', $title));
        $page = new Page($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$plain}\"; filename*=UTF-8''".rawurlencode($title),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-View-As' => 'pdf',
        ]);
        foreach ($from->headers->getCookies() as $cookie) {
            $page->headers->setCookie($cookie);
        }

        return $page;
    }
}
