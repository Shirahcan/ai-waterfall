<?php

namespace Shirahcan\AiClient\Laravel\DocumentFacts;

/** Who is looking at what was read out of one document, decided by the product (1.118.0). */
final class DocumentFactReader
{
    /**
     * @param  string  $ref  the product's own key for the file
     * @param  string  $person  the account id, kept with what they decide
     * @param  bool  $mayDecide  may confirm and correct; otherwise they only see
     * @param  list<string>  $keys  the facts this person sees, in this order; every one when empty
     * @param  ?\Closure(string, mixed, string): void  $decided  called with the fact's key, its value now (null: there is
     *                                                            none) and the decision, in the same transaction, so the
     *                                                            product's own column can never disagree
     */
    public function __construct(
        public readonly string $ref,
        public readonly string $person,
        public readonly bool $mayDecide = false,
        public readonly array $keys = [],
        public readonly ?\Closure $decided = null,
    ) {}
}
