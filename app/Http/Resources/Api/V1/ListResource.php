<?php

namespace App\Http\Resources\Api\V1;

use App\Catalog\Data\MediaSummary;
use App\Library\Data\UserMediaState;
use App\Library\ListTitles;
use App\Models\ListItem;
use App\Models\MediaList;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use LogicException;

/**
 * One of the user's lists. `systemKey` names the lists VideTrack maintains
 * itself (the watchlist, materialized provider collections); a null key is
 * a list the user made.
 *
 * @mixin MediaList
 */
class ListResource extends ApiResource
{
    /** @var LengthAwarePaginator<int, ListItem>|null */
    private ?LengthAwarePaginator $page = null;

    /** @var array<int, MediaSummary> by list item id */
    private array $cards = [];

    /** @var array<string, UserMediaState> */
    private array $states = [];

    /**
     * The list with a page of its items: a title position's card names its
     * show and season, as on the list's page, and carries the user's state;
     * `meta` and `links` describe the page. Not a constructor argument: a
     * resource collection hands its key in that place.
     *
     * @param  LengthAwarePaginator<int, ListItem>  $page
     * @param  array<int, MediaSummary>  $cards  each title position's card, by list item id
     * @param  array<string, UserMediaState>  $states  the library's "type:ref" map
     */
    public static function withPage(MediaList $list, LengthAwarePaginator $page, array $cards, array $states): self
    {
        $resource = new self($list);
        $resource->page = $page;
        $resource->cards = $cards;
        $resource->states = $states;

        return $resource->additional(ApiCollection::describePage($page));
    }

    /**
     * @return array{
     *     id: int,
     *     title: string,
     *     description: string|null,
     *     isPublic: bool,
     *     systemKey: string|null,
     *     itemsCount: int|null,
     *     createdAt: string|null,
     *     items?: list<ListItemResource>,
     * }
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // The watchlist stores no title; a client gets the name the app shows.
            'title' => ListTitles::shown($this->list()),
            'description' => $this->description,
            'isPublic' => (bool) $this->is_public,
            'systemKey' => $this->system_key,
            'itemsCount' => $this->items_count,
            'createdAt' => $this->created_at?->toIso8601String(),
            ...($this->page === null ? [] : ['items' => array_map(
                fn (ListItem $item): ListItemResource => new ListItemResource(
                    $item,
                    $item->mediaItem === null ? null : MediaSummaryResource::withState($this->cards[$item->id], $this->states),
                ),
                array_values($this->page->items()),
            )]),
        ];
    }

    private function list(): MediaList
    {
        return $this->resource instanceof MediaList ? $this->resource : throw new LogicException('A list resource wraps a list.');
    }
}
