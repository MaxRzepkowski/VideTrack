<?php

namespace App\Actions\Library;

use App\Models\ListItem;
use App\Models\MediaList;
use App\Support\Numbers;

/**
 * Puts one position at a place in the list's manual order, 1 being the first;
 * the others close up around it. A place past the end is the end. The way a
 * page of a long list is rearranged: the page never holds the whole order.
 */
final readonly class MoveListItem
{
    public function __construct(private ReorderListItems $reorder) {}

    public function execute(MediaList $list, ListItem $item, int $place): void
    {
        $ids = array_values(array_filter(Numbers::ints($list->items()->pluck('id')), fn (int $id): bool => $id !== $item->id));

        array_splice($ids, max(0, min($place - 1, count($ids))), 0, [$item->id]);

        $this->reorder->execute($list, $ids);
    }
}
