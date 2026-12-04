<?php

namespace App\Library\Data;

use App\Enums\SortDirection;
use App\Library\ListSort;
use JsonSerializable;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * How a list's positions are browsed: the search, the filters, the sort and
 * whether the owner is rearranging it. Rearranging shows the manual order
 * with nothing hidden, whatever the other values say, so leaving it brings
 * them back.
 */
#[TypeScript]
final readonly class ListBrowse implements JsonSerializable
{
    public function __construct(
        public ListSort $sort = ListSort::Order,
        public SortDirection $dir = SortDirection::Asc,
        /** Over the title, its show's and season's, and a person's or a company's name. */
        public ?string $q = null,
        public ?string $type = null,
        public ?string $genre = null,
        /** Calendar days, YYYY-MM-DD, on the day the position was added. */
        public ?string $from = null,
        public ?string $to = null,
        public bool $hideRated = false,
        /** Leave out what is completed: only what is still to watch stays in view, still on the list. */
        public bool $hideCompleted = false,
        public bool $editing = false,
    ) {}

    /** What orders the positions: rearranging is always the manual order, first to last. */
    public function effectiveSort(): ListSort
    {
        return $this->editing ? ListSort::Order : $this->sort;
    }

    public function effectiveDir(): SortDirection
    {
        return $this->editing ? SortDirection::Asc : $this->dir;
    }

    /**
     * The controls' state as the page reads it back.
     *
     * @return array{
     *     sort: value-of<ListSort>,
     *     dir: value-of<SortDirection>,
     *     q: string|null,
     *     type: string|null,
     *     genre: string|null,
     *     from: string|null,
     *     to: string|null,
     *     hideRated: bool,
     *     hideCompleted: bool,
     *     editing: bool
     * }
     */
    public function jsonSerialize(): array
    {
        return [
            'sort' => $this->sort->value,
            'dir' => $this->dir->value,
            'q' => $this->q,
            'type' => $this->type,
            'genre' => $this->genre,
            'from' => $this->from,
            'to' => $this->to,
            'hideRated' => $this->hideRated,
            'hideCompleted' => $this->hideCompleted,
            'editing' => $this->editing,
        ];
    }
}
