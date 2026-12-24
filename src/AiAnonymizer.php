<?php

namespace Shirahcan\AiClient;

/**
 * The layout-preserving document anonymizer (1.95.0; plan document-anonymizer-2026-12-20, phase 08).
 *
 * Send a resume, a cover letter or a reference letter (.pdf or .docx) and get back the SAME document with the
 * personal details removed or shortened by a policy ("John Doe" -> "John D", contacts gone, no orphaned dividers).
 * A scan or a photo is read and rewritten into a clean template instead, or drawn again as the page it is when the
 * policy says `rewriteAs: page` (1.112.0; what cannot be drawn well still comes back in the template).
 *
 * ⚠ QUEUED, NEVER INSIDE A REQUEST. submit() returns at once with an id; call status() from a queued job (or poll
 * from the page) until it is ready or failed, then file(). A repeat of the same file + policy + hints is a cache hit.
 *
 * Pass what the product already knows about the person as hints (`full_name`, `email`, `phone`, `address`, ...):
 * every written form of them is found with certainty before any model runs.
 */
class AiAnonymizer
{
    public const STANDARD = ['preset' => 'resume_standard'];

    public function __construct(private AiClient $client) {}

    /**
     * @param  array<string, mixed>  $policy  `{preset: resume_standard|strict_blind|custom, rules?, customAllowList?, ...}`
     * @param  array<string, string>  $hints
     */
    public function submit(string $bytes, string $filename, array $policy = self::STANDARD, array $hints = [], bool $audit = false): Anonymization
    {
        return Anonymization::fromAnswer($this->client->postMultipart('api/v1/anonymize', $this->parts($bytes, $filename, $policy, $hints, $audit), 180));
    }

    /** What WOULD change, without producing a file (the plan rides in metadata['plan']). */
    public function preview(string $bytes, string $filename, array $policy = self::STANDARD, array $hints = []): Anonymization
    {
        return Anonymization::fromAnswer($this->client->postMultipart('api/v1/anonymize/preview', $this->parts($bytes, $filename, $policy, $hints, false), 180));
    }

    public function status(string $id): Anonymization
    {
        return Anonymization::fromAnswer($this->client->getJson('api/v1/anonymize/'.rawurlencode($id)));
    }

    /**
     * The anonymized document. `$asPdf`: a Word result laid out as PDF pages (for a product that shows pages); a
     * PDF result is returned as it is. Throws when the pages cannot be made; the Word file is still there without it.
     *
     * @return array{bytes: string, content_type: string, filename: ?string}
     */
    public function file(string $id, bool $asPdf = false): array
    {
        return $this->client->getBytes('api/v1/anonymize/'.rawurlencode($id).'/file'.($asPdf ? '?format=pdf' : ''));
    }

    /** @return list<array<string, mixed>> */
    private function parts(string $bytes, string $filename, array $policy, array $hints, bool $audit): array
    {
        return [
            ['name' => 'file', 'contents' => $bytes, 'filename' => $filename],
            ['name' => 'policy', 'contents' => json_encode((object) $policy, JSON_UNESCAPED_UNICODE)],
            ['name' => 'hints', 'contents' => json_encode((object) array_filter($hints, fn ($v) => is_string($v) && trim($v) !== ''), JSON_UNESCAPED_UNICODE)],
            ['name' => 'audit', 'contents' => $audit ? '1' : '0'],
        ];
    }
}
