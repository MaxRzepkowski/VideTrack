<?php

namespace App\Actions\Media;

use App\Catalog\Data\CollectionRelations;
use App\Catalog\Data\MediaSummary;
use App\Catalog\MediaTypeRegistry;
use App\Http\Data\CollectionOverview;
use App\Library\CreatorStateQuery;
use App\Library\Data\ListBrowse;
use App\Library\Data\ListDetailsData;
use App\Library\Data\ListItemEntry;
use App\Library\LibraryStates;
use App\Library\ListBrowsing;
use App\Library\ListPositionCards;
use App\Library\ListTitles;
use App\Models\ListItem;
use App\Models\MediaList;
use App\Models\User;
use App\Support\PageInfo;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;

/**
 * A list's page: its header, one page of its positions as the viewer browses
 * them (titles, and people and companies as person- and company-typed
 * summaries) and the viewer's state for those cards. The statistics strip
 * runs over the whole list, so the page sends it after itself
 * ({@see BuildListStatistics}).
 */
final readonly class BuildListPage
{
    public const PER_PAGE = 50;

    public function __construct(
        private LibraryStates $states,
        private CreatorStateQuery $creatorStates,
        private ListBrowsing $browsing,
        private ListPositionCards $positionCards,
        private MediaTypeRegistry $types,
        private BuildCollectionOverview $collectionOverview,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(User $viewer, MediaList $list, ListBrowse $browse, int $page): array
    {
        $list->load('user');

        $relations = $list->isCollection() && $list->collection_relations !== null ? CollectionRelations::fromStored($list->collection_relations) : null;

        // Every prop that costs a query is a closure: a request for some of
        // them (the deferred statistics, a reload after a write) reads only
        // those. The page itself is read once, whichever of its props ask.
        $read = null;
        $current = function () use (&$read, $viewer, $list, $browse, $page): array {
            return $read ??= $this->page($viewer, $list, $browse, $page);
        };
        $summaries = fn (): Collection => $current()['items']->map(fn (ListItemEntry $item): MediaSummary => $item->media);

        return [
            'list' => new ListDetailsData(
                id: $list->id,
                title: $list->title,
                description: $list->description,
                systemKey: $list->system_key,
                displayTitle: ListTitles::shown($list),
                collection: $list->collectionSource(),
                isPublic: $list->is_public,
                backdropPath: $list->backdrop_path,
                // Where the provider serves one: the same Photos section a
                // title's page carries.
                backdrops: $list->images['backdrops'] ?? [],
                posters: $list->images['posters'] ?? [],
                owner: $list->user === null ? null : [
                    'id' => $list->user->id,
                    'name' => $list->user->name,
                    'username' => $list->user->username,
                    'avatar' => $list->user->avatar,
                ],
                isOwner: $list->user_id !== null && $list->user_id === $viewer->id,
                canDelete: $viewer->can('delete', $list),
                followMode: $list->isCollection()
                    ? $viewer->follows()->where('list_id', $list->id)->first()?->mode
                    : null,
                collectionRelations: $relations,
            ),
            'items' => fn (): Collection => $current()['items'],
            'pagination' => fn (): PageInfo => PageInfo::of($current()['positions']),
            // How many positions come before this page, in the order shown:
            // where a card stands on the list when it is rearranged.
            'offset' => fn (): int => ($current()['positions']->currentPage() - 1) * $current()['positions']->perPage(),
            'itemCount' => fn (): int => $list->items()->count(),
            'filters' => $browse,
            'typeOptions' => fn (): array => $this->browsing->types($list),
            'genreOptions' => fn (): array => $this->browsing->genres($list),
            // The saga as a whole; a list a user typed out has none.
            'collectionOverview' => fn (): ?CollectionOverview => $this->collectionOverview->execute($viewer, $list),
            // Every part of a collection, for its rating arc: a provider's
            // collection is as long as the provider says, not as a library grows.
            'collectionParts' => fn (): ?Collection => $list->isCollection() ? $this->entries($list->items()->with(ListPositionCards::RELATIONS)->get())->map(fn (ListItemEntry $item): MediaSummary => $item->media) : null,
            // People and companies sit outside the media type registry — no state.
            'userStates' => fn (): array => $this->states->resolve($viewer, $summaries()->filter(fn (MediaSummary $media) => $this->types->has($media->type))),
            // The person / company cards' counterpart: the bell and the lists.
            'creatorStates' => fn (): array => $this->creatorStates->ofSummaries($viewer, $summaries()),
        ];
    }

    /**
     * The page of positions as the viewer browses them; past the end (the last
     * position of the last page removed, an old address), the last page there is.
     *
     * @return array{positions: LengthAwarePaginator<int, ListItem>, items: Collection<int, ListItemEntry>}
     */
    private function page(User $viewer, MediaList $list, ListBrowse $browse, int $page): array
    {
        $positions = $this->browsing->page($viewer, $list, $browse, App::getLocale(), self::PER_PAGE, $page);

        if ($positions->isEmpty() && $positions->currentPage() > $positions->lastPage()) {
            $positions = $this->browsing->page($viewer, $list, $browse, App::getLocale(), self::PER_PAGE, $positions->lastPage());
        }

        return ['positions' => $positions, 'items' => $this->entries(collect($positions->items()))];
    }

    /**
     * @param  Collection<int, ListItem>  $positions
     * @return Collection<int, ListItemEntry>
     */
    private function entries(Collection $positions): Collection
    {
        return $positions
            ->map(function (ListItem $item): ?ListItemEntry {
                $card = $this->positionCards->of($item);

                return $card === null ? null : new ListItemEntry(id: $item->id, addedAt: $item->created_at?->toIso8601String(), media: $card);
            })
            ->filter()
            ->values();
    }
}
