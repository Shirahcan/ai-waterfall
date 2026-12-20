<?php

namespace Shirahcan\AiClient;

/**
 * Document tools on ai-service (1.98.0; plan document-tools-2026-12-21). First: a document's language, so a product
 * can offer a translated view to a reader who does not read it.
 *
 * A text PDF or Word file is identified from its own text with no AI; a scan or a photo (JPEG, PNG, WebP) has one
 * page read by the AI waterfall (sensitive credentials only). Never an OCR guess.
 *
 * ⚠ QUEUED, NEVER INSIDE A REQUEST. language() returns at once with an id; call languageStatus() from a queued job
 * until it is ready or failed. A repeat of the same file is a cache hit (ready at once).
 */
class AiDocuments
{
    public function __construct(private AiClient $client) {}

    public function language(string $bytes, string $filename): DocumentLanguage
    {
        return DocumentLanguage::fromAnswer($this->client->postMultipart('api/v1/documents/language',
            [['name' => 'file', 'contents' => $bytes, 'filename' => $filename]], 120));
    }

    public function languageStatus(string $id): DocumentLanguage
    {
        return DocumentLanguage::fromAnswer($this->client->getJson('api/v1/documents/language/'.rawurlencode($id)));
    }

    /**
     * A translated view (1.99.0): in place for a text PDF or Word file, a clean template for a scan or photo. A WORKING
     * translation, never a certified one. To translate an anonymized copy, send the anonymizer's RESULT file.
     *
     * @param  string  $target  the reader's language code ("en")
     * @param  ?string  $sourceLanguage  the document's language when already known (from language()), else detected
     */
    public function translate(string $bytes, string $filename, string $target, ?string $sourceLanguage = null): DocumentTranslation
    {
        $parts = [['name' => 'file', 'contents' => $bytes, 'filename' => $filename], ['name' => 'target', 'contents' => $target]];
        if ($sourceLanguage !== null && $sourceLanguage !== '') {
            $parts[] = ['name' => 'source_language', 'contents' => $sourceLanguage];
        }

        return DocumentTranslation::fromAnswer($this->client->postMultipart('api/v1/documents/translate', $parts, 180));
    }

    public function translationStatus(string $id): DocumentTranslation
    {
        return DocumentTranslation::fromAnswer($this->client->getJson('api/v1/documents/translate/'.rawurlencode($id)));
    }

    /**
     * The translated document. `$asPdf`: a Word result laid out as PDF pages.
     *
     * @return array{bytes: string, content_type: string, filename: ?string}
     */
    public function translationFile(string $id, bool $asPdf = false): array
    {
        return $this->client->getBytes('api/v1/documents/translate/'.rawurlencode($id).'/file'.($asPdf ? '?format=pdf' : ''));
    }
}
