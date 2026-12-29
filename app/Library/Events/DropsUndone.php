<?php

namespace App\Library\Events;

use App\Library\MutationSource;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** The correction is remembered for future imports. The history write announces its own resulting state. */
final readonly class DropsUndone implements ShouldDispatchAfterCommit
{
    /** @param list<int> $playIds */
    public function __construct(
        public int $userId,
        public MutationSource $source,
        public array $playIds,
    ) {}
}
