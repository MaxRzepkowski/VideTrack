<?php

namespace App\Catalog\Data;

use App\Catalog\MediaKind;

/** A title asked for by its id in one catalogue: the catalogue, the id, and what the title is. */
final readonly class IdQuery
{
    public function __construct(
        public string $source,
        public string $id,
        public MediaKind $kind,
    ) {}
}
