<?php

namespace App\Library\Events;

use App\Library\MutationSource;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** A legacy count now identifies specific issues without assigning reading dates. */
final readonly class IssueReadsRestored implements ShouldDispatchAfterCommit
{
    public function __construct(
        public int $userId,
        public MutationSource $source,
        public int $rootId,
        public bool $duringIssueReorder = false,
    ) {}
}
