<?php

namespace App\Library\Data;

use App\Models\MediaItem;

/** Unavailable issues are eligible for a later restore. Deliberately removed issues are not. */
final readonly class IssueReadMapping
{
    /**
     * @param  list<MediaItem>  $issues
     * @param  list<string>  $pendingRefs
     */
    public function __construct(
        public array $issues,
        public array $pendingRefs = [],
        public bool $priorAttempt = false,
    ) {}
}
