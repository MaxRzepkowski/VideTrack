<?php

namespace App\Catalog\Data;

/** A title asked for by an id, and what it is called here and everywhere else. */
final readonly class IdLookup
{
    /**
     * @param  array<string, string>  $ids  catalogue => id, empty when nothing was found
     */
    public function __construct(
        public IdQuery $query,
        /** Null when no catalogue here knows the id. */
        public ?MediaSummary $match = null,
        public array $ids = [],
        /** The catalogue could not be asked: unknown, not missing. */
        public bool $unavailable = false,
    ) {}
}
