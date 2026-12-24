<?php

namespace Shirahcan\AiClient\Laravel\Fillable;

/** Where a product keeps the documents: its own storage, its own retention. Bind an implementation. */
interface FillableFiles
{
    /** Keeps the bytes for good and returns the product's own key for them. */
    public function put(string $bytes, string $filename): string;

    public function get(string $ref): ?string;
}
