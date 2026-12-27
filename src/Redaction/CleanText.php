<?php

namespace Shirahcan\AiClient\Redaction;

/** A text after {@see TextAnonymizer}, and what was changed in it (1.145.0). */
final class CleanText
{
    /** @param  list<array{type: string, original: string, replacement: string, action: string}>  $found  in reading order */
    public function __construct(public readonly string $text, public readonly array $found = []) {}
}
