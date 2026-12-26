<?php

namespace Shirahcan\AiClient\Laravel\DocumentJobs;

use Illuminate\Support\Facades\DB;
use Shirahcan\AiClient\AiClient;

/**
 * The document jobs an assistant started in a chat: translate, anonymize, edit, write (1.117.0).
 *
 * The engine answers a document tool with a `file_result` card that names ai-service's job. The card polls and downloads
 * through the product, so somebody has to know whose job it is: ai-service only knows the product. This is that record,
 * for every product, with the two answers the card asks for.
 *
 * ⚠ ONLY THE PERSON WHOSE CHAT STARTED A JOB REACHES IT. Anyone else reads null, as if it did not exist.
 */
class DocumentJobs
{
    public const TABLE = 'ai_document_jobs';

    public const KINDS = ['translate', 'anonymize', 'edit', 'generate'];

    public function __construct(private AiClient $ai) {}

    /**
     * Keep whose job a card is. `$card` is {@see \Shirahcan\AiClient\Chat\ChatTurnResult::fileResult()}. Asked again for
     * the same job it changes nothing, so a job can never change hands.
     *
     * @param  array<string, mixed>  $card
     */
    public function remember(string $owner, array $card, ?string $conversation = null): void
    {
        $kind = (string) ($card['job'] ?? '');
        $id = (string) ($card['id'] ?? '');
        if ($owner === '' || $id === '' || ! in_array($kind, self::KINDS, true)) {
            return;
        }
        $name = $card['filename'] ?? null;
        DB::table(self::TABLE)->insertOrIgnore([
            'owner_ref' => $owner, 'kind' => $kind, 'job_id' => $id, 'conversation_ref' => $conversation,
            'filename' => is_string($name) ? mb_substr($name, 0, 255) : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Where a job stands, in the shape ai-ui's file card polls; null when it is not this person's.
     *
     * @return ?array{status: string, note?: string, error?: string}
     */
    public function state(string $owner, string $kind, string $id): ?array
    {
        if ($this->owned($owner, $kind, $id) === null) {
            return null;
        }
        $job = match ($kind) {
            'translate' => $this->ai->documents()->translationStatus($id),
            'anonymize' => $this->ai->anonymizer()->status($id),
            'edit' => $this->ai->documents()->editStatus($id),
            'generate' => $this->ai->documents()->generateStatus($id),
        };
        $error = trim((string) $job->error);

        // The card sits in the assistant's own panel, so it speaks in the first person.
        return array_filter([
            'status' => $job->status,
            'note' => $kind === 'translate' && $job->isReady() ? 'This is a working translation, not a certified one.' : null,
            'error' => $job->isFailed() ? ($error !== '' ? $error : 'I could not finish this file.') : null,
        ], static fn ($v) => $v !== null);
    }

    /**
     * The finished file; null when it is not this person's.
     *
     * @return ?array{bytes: string, content_type: string, filename: string}
     */
    public function file(string $owner, string $kind, string $id): ?array
    {
        $job = $this->owned($owner, $kind, $id);
        if ($job === null) {
            return null;
        }
        $file = match ($kind) {
            'translate' => $this->ai->documents()->translationFile($id),
            'anonymize' => $this->ai->anonymizer()->file($id),
            'edit' => $this->ai->documents()->editFile($id),
            'generate' => $this->ai->documents()->generateFile($id),
        };

        return [
            'bytes' => $file['bytes'],
            'content_type' => (string) ($file['content_type'] ?? 'application/octet-stream'),
            'filename' => (string) (($file['filename'] ?? null) ?: ($job->filename ?: 'document')),
        ];
    }

    private function owned(string $owner, string $kind, string $id): ?object
    {
        return $owner === '' || ! in_array($kind, self::KINDS, true) ? null
            : DB::table(self::TABLE)->where('owner_ref', $owner)->where('kind', $kind)->where('job_id', $id)->first();
    }
}
