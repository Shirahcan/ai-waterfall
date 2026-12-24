<?php

namespace Shirahcan\AiClient\Laravel\Fillable;

use DomainException;

/** A step that is not allowed now, in words for the person. `$missing` is blank id => what to do about it. */
final class CannotDoThat extends DomainException
{
    /** @param  array<string, string>  $missing */
    public function __construct(string $message, public readonly array $missing = [])
    {
        parent::__construct($message);
    }
}
