<?php

namespace App\Catalog\Data;

use App\Models\MediaItem;

/** The existing rows to write at their new positions and the missing branches to retire. */
final readonly class PartChanges
{
    /**
     * @param  array<string, MediaItem>  $matched  by the incoming summary's key
     * @param  list<int>  $vanished  topmost parts of missing branches
     * @param  array<string, list<int>>  $previouslyGone  earlier withdrawals by type
     * @param  list<int>  $withdrawn  all newly missing parts, including the children of missing seasons
     */
    public function __construct(public array $matched, public array $vanished, public array $previouslyGone, public array $withdrawn) {}
}
