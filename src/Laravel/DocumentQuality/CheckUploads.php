<?php

namespace Shirahcan\AiClient\Laravel\DocumentQuality;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Every document that arrives through a route wearing this is checked for being readable (1.134.0), wherever the route puts
 * it. The answer to the upload carries one pass for each file in `X-Upload-Checks`, in the order they were sent; ai-ui's
 * `receiveUploadChecks` takes them and `UploadCheckNotes` draws what is found.
 *
 * ⚠ It never refuses, slows or fails an upload: the check is queued after the route has answered well. A route that asks
 * about its own document ({@see DocumentQualities::ask()}) is not checked twice: the pass is for that answer.
 *
 * The product decides which routes and whether it is on: wrap it in a middleware of your own.
 */
final class CheckUploads
{
    public const HEADER = 'X-Upload-Checks';

    private const MOST = 10;

    public function __construct(private readonly UploadChecks $checks, private readonly DocumentQualities $store) {}

    public function handle(Request $request, Closure $next): Response
    {
        $files = array_slice(array_values(array_filter(Arr::flatten($request->allFiles()), fn ($f) => $f instanceof UploadedFile)), 0, self::MOST);
        if ($files === []) {
            return $next($request);
        }
        // Before the route has it: a route may move the file away.
        $this->store->startListening();
        $held = array_map(fn (UploadedFile $file): ?string => $this->quietly(fn () => $this->checks->hold($file)), $files);
        $accepted = false;
        try {
            $response = $next($request);
            $accepted = $response->isSuccessful();
        } finally {
            $own = $this->store->askedSinceListening();
            if (! $accepted) {
                $this->quietly(fn () => $this->store->forgetStoredSinceListening());
            }
            if (! $accepted || $own !== []) {
                $this->quietly(fn () => array_map($this->checks->release(...), array_filter($held)));
            }
        }
        if ($accepted) {
            $refs = $own !== [] ? array_slice($own, 0, self::MOST) : $held;
            $this->quietly(function () use ($refs, $own, $response) {
                if ($own === []) {
                    array_map($this->checks->ask(...), array_filter($refs));
                }
                if (array_filter($refs) !== []) {
                    $response->headers->set(self::HEADER, implode(',', array_map(fn (?string $ref) => $ref === null ? '' : $this->checks->pass($ref), $refs)));
                }
            });
        }

        return $response;
    }

    private function quietly(callable $do): mixed
    {
        try {
            return $do();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
