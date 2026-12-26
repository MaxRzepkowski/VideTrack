<?php

namespace App\Tracking\Data;

/** What one pass over a followed creator changed. */
final readonly class CreatorSyncResult
{
    /**
     * @param  list<string>  $errors  titles (or the creator) the provider could not serve; one that asked to be waited out is not among them
     * @param  bool  $read  false when the provider asked to be waited out before the creator's page was read
     */
    public function __construct(
        public int $created = 0,
        public int $removed = 0,
        public array $errors = [],
        public bool $read = true,
    ) {}
}
