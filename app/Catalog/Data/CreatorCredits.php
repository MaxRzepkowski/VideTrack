<?php

namespace App\Catalog\Data;

/**
 * A page of a creator's titles, each once, with `hasMore` saying more
 * follow behind this one.
 */
final readonly class CreatorCredits
{
    /**
     * @param  list<CreditedTitle>  $titles
     */
    public function __construct(
        /** Null on a company's or network's later chunks, which come without the creator's details. */
        public ?string $name,
        public array $titles,
        public bool $hasMore = false,
        /** The catalogue failed and these are the creator's titles the library holds, which may be far from all. */
        public bool $fromLibrary = false,
    ) {}
}
