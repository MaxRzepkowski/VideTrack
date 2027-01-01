<?php

namespace App\Library\Events;

use App\Library\MutationSource;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * One history entry was given another date, or none. Not a new viewing: the
 * entry stays the same one, but it can change places with the others.
 */
final readonly class PlayRedated implements ShouldDispatchAfterCommit
{
    public function __construct(
        public int $userId,
        public MutationSource $source,
        public int $itemId,
        public int $rootId,
        public int $playId,
        public ?CarbonImmutable $watchedAt,
        public ?CarbonImmutable $previous,
    ) {}
}
