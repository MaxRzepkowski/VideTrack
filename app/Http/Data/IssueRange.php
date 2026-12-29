<?php

namespace App\Http\Data;

use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\IssuePage;

/** The page is public. The complete reading order stays on the server for progress. */
final readonly class IssueRange
{
    /** @param list<IssueEntry> $index */
    public function __construct(
        public ?IssuePage $page,
        public array $index,
    ) {}
}
