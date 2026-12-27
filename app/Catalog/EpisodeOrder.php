<?php

namespace App\Catalog;

use App\Catalog\Data\CascadeLeaf;
use App\Models\MediaItem;

/**
 * Where a part of a title sits among the others in the order they are
 * watched: season by season, episode by episode, specials outside it as
 * in every cascade.
 */
final readonly class EpisodeOrder
{
    public function __construct(private Hierarchy $hierarchy) {}

    /**
     * The ids of the parts just before and just after it; null at either
     * end, and both for one outside the order (a special).
     *
     * @return array{before: int|null, after: int|null}
     */
    public function around(MediaItem $part): array
    {
        $root = $this->hierarchy->rootOf($part);
        $ids = array_map(fn (CascadeLeaf $leaf): int => $leaf->id, $this->hierarchy->cascadeLeaves(collect([$root]), today())[$root->id] ?? []);
        $at = array_search($part->id, $ids, true);

        if ($at === false) {
            return ['before' => null, 'after' => null];
        }

        return ['before' => $ids[$at - 1] ?? null, 'after' => $ids[$at + 1] ?? null];
    }
}
