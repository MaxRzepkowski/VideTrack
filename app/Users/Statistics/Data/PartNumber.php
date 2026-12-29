<?php

namespace App\Users\Statistics\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The episode and season numbers, or the number printed on a comic issue. */
#[TypeScript]
final readonly class PartNumber
{
    public function __construct(
        /** The number of the part's parent; null when the parent is the title itself. */
        public ?int $season,
        public int|string|null $number,
    ) {}
}
