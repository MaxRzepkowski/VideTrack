<?php

namespace App\Actions\Media;

use App\Catalog\Hierarchy;
use App\Library\LibraryHolders;
use App\Models\MediaItem;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a title, or a part of one, with everything below it, when nobody
 * holds anything on that tree. Asked in the transaction that deletes it, so a
 * viewing, rating or list entry written meanwhile keeps the tree.
 */
final readonly class DeleteUnheldTree
{
    public function __construct(
        private Hierarchy $hierarchy,
        private LibraryHolders $holders,
    ) {}

    /** @return bool whether it went */
    public function execute(MediaItem $node): bool
    {
        return DB::transaction(function () use ($node): bool {
            if (! $this->holders->isOrphan($this->hierarchy->subtreeIds($node))) {
                return false;
            }

            $node->delete();

            return true;
        });
    }
}
