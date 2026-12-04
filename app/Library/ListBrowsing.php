<?php

namespace App\Library;

use App\Catalog\AncestorSql;
use App\Catalog\Creators\CreatorKind;
use App\Catalog\ReaderTitleSql;
use App\Catalog\StoredGenres;
use App\Enums\SortDirection;
use App\Library\Data\ListBrowse;
use App\Models\ListItem;
use App\Models\MediaList;
use App\Models\User;
use App\Support\LikePattern;
use App\Support\Payload;
use App\Users\TitleFilters;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\LazyCollection;

/**
 * A list's positions as the viewer browses them, searched, filtered and
 * sorted in the database, so a page of a list of thousands reads one page.
 * A position is a title, a person or a company: a person or a company has
 * no state of the viewer's, so the toggles that read one never hide it, and
 * an axis it has no value on sinks it to the bottom with the other blanks.
 */
final readonly class ListBrowsing
{
    /** Positions read from the database at a time for a whole list. */
    private const CHUNK = 200;

    public function __construct(
        private TitleFilters $titles,
    ) {}

    /**
     * One page of the positions, with what their cards read.
     *
     * @return LengthAwarePaginator<int, ListItem>
     */
    public function page(User $viewer, MediaList $list, ListBrowse $browse, string $locale, int $perPage, int $page): LengthAwarePaginator
    {
        return $this->positions($viewer, $list, $browse, $locale)->paginate($perPage, page: $page);
    }

    /**
     * Every position in the order browsed, a chunk at a time, with what their
     * cards read: for a file of the whole list.
     *
     * @return LazyCollection<int, ListItem>
     */
    public function all(User $viewer, MediaList $list, ListBrowse $browse, string $locale): LazyCollection
    {
        return $this->positions($viewer, $list, $browse, $locale)->lazy(self::CHUNK);
    }

    /**
     * @return Builder<ListItem>
     */
    private function positions(User $viewer, MediaList $list, ListBrowse $browse, string $locale): Builder
    {
        $query = ListItem::query()
            ->with(ListPositionCards::RELATIONS)
            ->select('list_items.*')
            ->where('list_items.list_id', $list->id)
            ->leftJoin('media_items', 'media_items.id', '=', 'list_items.media_item_id')
            ->leftJoin('people', 'people.id', '=', 'list_items.person_id')
            ->leftJoin('companies', 'companies.id', '=', 'list_items.company_id');

        if (! $browse->editing) {
            $this->filter($query, $viewer, $browse);
        }

        $this->sort($query, $viewer, $browse->effectiveSort(), $browse->effectiveDir(), $locale);

        return $query;
    }

    /**
     * The types on the list, for the type filter: the titles' own, and the
     * person and company cards when it holds any.
     *
     * @return list<string>
     */
    public function types(MediaList $list): array
    {
        return Payload::strings(ListItem::query()
            ->leftJoin('media_items', 'media_items.id', '=', 'list_items.media_item_id')
            ->where('list_items.list_id', $list->id)
            ->selectRaw('distinct case when list_items.person_id is not null then ? when list_items.company_id is not null then ? else media_items.type end as card_type', [CreatorKind::PERSON_CARD, CreatorKind::COMPANY_CARD])
            ->toBase()
            ->pluck('card_type')
            ->all());
    }

    /**
     * The genres present on this list, not across the account: the options
     * describe the set in front of you. A season or an episode carries its
     * show's, as the genre filter reads them.
     *
     * @return list<string>
     */
    public function genres(MediaList $list): array
    {
        $roots = ListItem::query()->join('media_items', 'media_items.id', '=', 'list_items.media_item_id')->where('list_items.list_id', $list->id);
        AncestorSql::join($roots);

        $genres = StoredGenres::ofTitles($roots->selectRaw(AncestorSql::rootColumn('id'))->toBase());

        sort($genres, SORT_NATURAL | SORT_FLAG_CASE);

        return $genres;
    }

    /**
     * @param  Builder<ListItem>  $query
     */
    private function filter(Builder $query, User $viewer, ListBrowse $browse): void
    {
        if ($browse->q !== null || $browse->genre !== null) {
            AncestorSql::join($query);
        }

        $term = $browse->q;

        if ($term !== null) {
            $like = LikePattern::containing($term);

            $query->where(function (Builder $sub) use ($term, $like): void {
                $this->titles->orTitleContains($sub, $term);
                $sub->orWhereRaw('people.name like ? escape ?', [$like, LikePattern::ESCAPE])
                    ->orWhereRaw('companies.name like ? escape ?', [$like, LikePattern::ESCAPE]);
            });
        }

        if ($browse->type === CreatorKind::PERSON_CARD) {
            $query->whereNotNull('list_items.person_id');
        } elseif ($browse->type === CreatorKind::COMPANY_CARD) {
            $query->whereNotNull('list_items.company_id');
        } elseif ($browse->type !== null) {
            $query->where('media_items.type', $browse->type);
        }

        if ($browse->genre !== null) {
            $this->titles->withGenre($query, $browse->genre);
        }

        // The list's own date axis is when the position was added, on the
        // instance's clock the column is stored on.
        if ($browse->from !== null) {
            $query->whereDate('list_items.created_at', '>=', $browse->from);
        }

        if ($browse->to !== null) {
            $query->whereDate('list_items.created_at', '<=', $browse->to);
        }

        if ($browse->hideRated) {
            $this->titles->withoutRated($query, $viewer, 'list_items.media_item_id');
        }

        if ($browse->hideCompleted) {
            $query->whereNotExists(fn (QueryBuilder $sub) => $sub
                ->from('library_entries as completed_entries')
                ->whereColumn('completed_entries.media_item_id', 'list_items.media_item_id')
                ->where('completed_entries.user_id', $viewer->id)
                ->where('completed_entries.watched', true));
        }
    }

    /**
     * Ties keep the manual order, so a sort reads the list's own order
     * within every group of equal values.
     *
     * @param  Builder<ListItem>  $query
     */
    private function sort(Builder $query, User $viewer, ListSort $sort, SortDirection $dir, string $locale): void
    {
        $direction = $dir === SortDirection::Asc ? 'asc' : 'desc';

        match ($sort) {
            ListSort::Order => $query->orderBy('list_items.position', $direction),
            ListSort::Added => $query->orderBy('list_items.created_at', $direction),
            // The name on the card: the title in the reader's language, a person's or a company's name.
            ListSort::Az => $query->orderBy(new ReaderTitleSql(
                $locale,
                'coalesce((select %s from media_items as titled where titled.id = list_items.media_item_id), people.name, companies.name) collate nocase',
            ), $direction),
            ListSort::Release => $this->blanksLast($query, 'media_items.release_date', $direction),
            ListSort::TotalRuntime => $this->blanksLast($query, 'media_items.total_runtime', $direction),
            ListSort::Community => $this->blanksLast($query, 'media_items.community_rating', $direction),
            ListSort::Rating => $this->blanksLast(
                $query->leftJoin('ratings as my_ratings', fn (JoinClause $join) => $join
                    ->on('my_ratings.media_item_id', '=', 'list_items.media_item_id')
                    ->where('my_ratings.user_id', '=', $viewer->id)),
                'my_ratings.rating',
                $direction,
            ),
        };

        $query->orderBy('list_items.position')->orderBy('list_items.id');
    }

    /**
     * An axis a position has no value on sinks to the bottom, whichever way
     * the rest runs.
     *
     * @param  Builder<ListItem>  $query
     * @param  literal-string  $column
     * @param  'asc'|'desc'  $direction
     * @return Builder<ListItem>
     */
    private function blanksLast(Builder $query, string $column, string $direction): Builder
    {
        return $query->orderByRaw("{$column} is null")->orderBy($column, $direction);
    }
}
