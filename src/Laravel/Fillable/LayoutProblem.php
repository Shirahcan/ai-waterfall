<?php

namespace Shirahcan\AiClient\Laravel\Fillable;

use DomainException;

/** Why a layout cannot be used yet: every reason, in words a person can act on. */
final class LayoutProblem extends DomainException
{
    /** @param  list<string>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode(' ', $problems));
    }
}
