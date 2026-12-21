<?php

namespace Shirahcan\AiClient;

/**
 * One document edit or letter generation as ai-service reports it (1.102.0; plan document-tools-2026-12-21, 04c).
 *
 * An edit's metadata lists every operation with its status: `applied` (with a count), `not_found` or `invalid`
 * (with a reason). Nothing is applied approximately, so a `not_found` is the answer to give the person, never retried
 * with a looser match. A letter's metadata says where its fields came from (`fields` or `draft`) and their names.
 */
final class DocumentToolRun
{
    public const QUEUED = 'queued';

    public const WORKING = 'working';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /** @param  array<string, mixed>  $metadata */
    public function __construct(
        public readonly string $id,
        public readonly string $kind,
        public readonly string $status,
        public readonly ?string $template = null,
        public readonly ?string $format = null,
        public readonly ?string $resultMime = null,
        public readonly array $metadata = [],
        public readonly ?string $error = null,
    ) {}

    public static function fromAnswer(array $a): self
    {
        $s = fn (string $k) => isset($a[$k]) ? (string) $a[$k] : null;

        return new self((string) ($a['id'] ?? ''), (string) ($a['kind'] ?? ''), (string) ($a['status'] ?? self::FAILED),
            $s('template'), $s('format'), $s('result_mime'), (array) ($a['metadata'] ?? []), $s('error'));
    }

    public function isReady(): bool
    {
        return $this->status === self::READY;
    }

    public function isFailed(): bool
    {
        return $this->status === self::FAILED;
    }

    public function isPending(): bool
    {
        return in_array($this->status, [self::QUEUED, self::WORKING], true);
    }

    /**
     * An edit's operations by status, e.g. ['applied' => [0, 2], 'not_found' => [1]] (indexes into what was sent).
     *
     * @return array<string, list<int>>
     */
    public function operationsByStatus(): array
    {
        $out = [];
        foreach ((array) ($this->metadata['operations'] ?? []) as $op) {
            $out[(string) ($op['status'] ?? 'invalid')][] = (int) ($op['index'] ?? 0);
        }

        return $out;
    }
}
