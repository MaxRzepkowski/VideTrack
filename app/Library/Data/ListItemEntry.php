<?php

namespace App\Library\Data;

use App\Catalog\Data\MediaSummary;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One position on a list's page: a title, or a person or a company carried as
 * a card of their own type.
 */
#[TypeScript]
final readonly class ListItemEntry
{
    public function __construct(
        public int $id,
        public ?string $addedAt,
        public MediaSummary $media,
    ) {}
}
