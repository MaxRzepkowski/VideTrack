<?php

namespace App\Library\Data;

use App\Library\MutationSource;

/** Shared by the additions from one write, even when an outer transaction defers their events. */
final readonly class ListItemBatch
{
    public function __construct(
        public int $userId,
        public MutationSource $source,
        public int $listId,
    ) {}
}
