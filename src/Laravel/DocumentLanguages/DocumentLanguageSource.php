<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

/**
 * A product's glue to the shared language store (1.100.0, document-tools 07a1). The kit owns the store, the job and the
 * backfill; the product only says which documents it holds and how to fetch one. Bind it in the product's provider:
 * `$this->app->bind(DocumentLanguageSource::class, MyDocumentSource::class)`.
 */
interface DocumentLanguageSource
{
    /**
     * The file behind a ref, or null when it is gone (deleted, or the storage refused): the check is then recorded as
     * failed with that reason, never guessed.
     *
     * @return ?array{bytes: string, name: string}
     */
    public function bytes(string $ref): ?array;

    /**
     * Every document ref the product holds, oldest first, lazily. The backfill skips refs already checked, so this
     * may yield everything on every run.
     *
     * @return iterable<string>
     */
    public function refs(): iterable;
}
