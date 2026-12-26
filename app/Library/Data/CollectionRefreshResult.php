<?php

namespace App\Library\Data;

/** What one pass over the stored provider collections did. */
final readonly class CollectionRefreshResult
{
    /**
     * @param  int  $total  collections stored when the pass began
     * @param  int  $refreshed  of those, brought up to what their provider served of them
     * @param  int  $notified  new-part notifications sent
     * @param  list<string>  $removed  a line for each collection its provider no longer has
     * @param  list<string>  $skipped  a line for each collection kept while its provider is disabled
     * @param  list<string>  $errors  what a provider said of each collection it failed on, worded for a reader
     */
    public function __construct(
        public int $total,
        public int $refreshed,
        public int $notified,
        public array $removed,
        public array $skipped,
        public array $errors,
    ) {}
}
