<?php

namespace Shirahcan\AiClient\Laravel\DocumentLanguages;

/** One person looking at one document they were already allowed to open (1.117.0). The product decides all four. */
final class TranslatedViewReader
{
    /**
     * @param  string  $ref  the document, as the product's {@see DocumentLanguageSource} knows it
     * @param  string  $reader  the product's id for the person
     * @param  list<?string>  $likely  what the product knows of their languages, likeliest first
     * @param  bool  $mayReword  may they change the words everyone else reads? One translation is shared by all readers
     */
    public function __construct(
        public readonly string $ref,
        public readonly string $reader,
        public readonly array $likely = [],
        public readonly bool $mayReword = false,
    ) {}
}
