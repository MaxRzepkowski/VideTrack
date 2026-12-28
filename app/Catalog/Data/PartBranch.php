<?php

namespace App\Catalog\Data;

/** A provider's part and all the parts listed beneath it in this response. */
final readonly class PartBranch
{
    /** @param  list<self>  $children */
    public function __construct(
        public MediaSummary $summary,
        public array $children,
        public ?int $total,
    ) {}
}
