<?php

namespace App\Library\Events;

use App\Library\MutationSource;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** An undated reading has no play id and cannot be announced as a removed play. */
final readonly class IssueReadsRemoved implements ShouldDispatchAfterCommit
{
    public function __construct(
        public int $userId,
        public MutationSource $source,
        public int $rootId,
    ) {}
}
