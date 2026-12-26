<?php

namespace App\Catalog\Creators;

/** What one pass over the stored people and companies did. */
final readonly class CreatorRefreshResult
{
    /**
     * @param  int  $total  creators the pass covers
     * @param  int  $refreshed  of those, rewritten from what their provider says
     * @param  list<string>  $kept  a line for each creator no provider here serves any more, left as it was
     * @param  list<string>  $errors  what a provider said of each creator it failed on, worded for a reader
     */
    public function __construct(
        public int $total,
        public int $refreshed,
        public array $kept,
        public array $errors,
    ) {}
}
