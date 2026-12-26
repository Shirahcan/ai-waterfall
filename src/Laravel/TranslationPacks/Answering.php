<?php

namespace Shirahcan\AiClient\Laravel\TranslationPacks;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Shirahcan\AiClient\Exceptions\AiUnavailableException;
use Shirahcan\AiClient\Laravel\Fillable\CannotDoThat;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** @internal What both sides of a pack answer alike: a refusal in words, and a file nobody caches. */
trait Answering
{
    private function said(Closure $do): JsonResponse|Response
    {
        try {
            return $do();
        } catch (CannotDoThat $e) {
            return $this->refuse($e->getMessage(), 422, $e->missing);
        } catch (HttpExceptionInterface $e) {
            return $this->refuse($e->getMessage(), $e->getStatusCode());
        } catch (AiUnavailableException $e) {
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
    private function data(array $data): JsonResponse
    {
        return new JsonResponse(['success' => true, 'data' => $data], 200, ['Cache-Control' => 'no-store, private']);
    }

    /** @param  list<string>  $allowed */
    private function sendFile(PackFiles $files, TranslationPack $pack, string $which, array $allowed): JsonResponse|Response
    {
        $file = in_array($which, $allowed, true) ? $pack->file($which) : null;
        $bytes = $file === null ? null : $files->read($file);
        if ($bytes === null) {
            return $this->refuse('That file is not there.', 404);
        }
        $plain = str_replace(['"', '\\', '/'], '', (string) preg_replace('/[^\x20-\x7E]/', '_', $file['name']));

        return new Response($bytes, 200, ['Content-Type' => $file['mime'], 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store, private',
            'Content-Disposition' => 'attachment; filename="'.$plain."\"; filename*=UTF-8''".rawurlencode($file['name'])]);
    }

    /** @return array<string, string> which => name, for the files there are */
    private function names(TranslationPack $pack, array $allowed): array
    {
        return array_map(fn (array $f) => $f['name'], array_intersect_key($pack->files ?? [], array_flip($allowed)));
    }
}
