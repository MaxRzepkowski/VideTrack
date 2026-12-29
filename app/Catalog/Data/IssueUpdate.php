<?php

namespace App\Catalog\Data;

/** The confirmed order and the subset newly listed since the previous refresh. */
final readonly class IssueUpdate
{
    /**
     * @param  list<IssueEntry>  $index
     * @param  list<string>  $added  Full issue references.
     */
    public function __construct(
        public array $index,
        public array $added = [],
    ) {}
}
