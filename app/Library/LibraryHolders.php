<?php

namespace App\Library;

use App\Catalog\AncestorSql;
use App\Catalog\Creators\CreatorKind;
use App\Catalog\Hierarchy;
use App\Models\Favorite;
use App\Models\Follow;
use App\Models\LibraryEntry;
use App\Models\ListItem;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\Rating;
use App\Models\WatchCycle;
use App\Support\Numbers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who keeps a title in their library. One answer for every question that
 * depends on it: whether a title its source dropped may be deleted, and whom
 * to tell that it became an archive entry.
 */
final readonly class LibraryHolders
{
    /** How many items one question names: well under the database's bound on parameters. */
    private const CHUNK = 5000;

    /** How many trees are climbed together. */
    private const ROOTS_AT_ONCE = 50;

    public function __construct(private Hierarchy $hierarchy) {}

    /** A reading without a known date protects its issue just as a dated play does. */
    private function history(): QueryBuilder
    {
        $columns = ['user_id', 'media_item_id'];
        $history = Play::query()->select($columns)->toBase()
            ->unionAll(DB::table('undated_issue_reads')->select($columns))
            ->unionAll(UndatedIssueReads::pending()->select($columns));

        return DB::query()->fromSub($history, 'history');
    }

    /**
     * Users holding anything on these items: a play, rating, favorite, open
     * state, rewatch cycle, a bell or mute of their own, or an entry on one
     * of their own lists. A bell a followed creator rang is not theirs: a
     * title only it holds is one the user may never have seen.
     *
     * @param  Collection<int, int>  $ids
     * @return Collection<int, int>
     */
    public function userIds(Collection $ids): Collection
    {
        $held = collect([
            $this->history()->whereIn('media_item_id', $ids)->distinct()->pluck('user_id'),
            Rating::query()->whereIn('media_item_id', $ids)->distinct()->pluck('user_id'),
            Favorite::query()->whereIn('media_item_id', $ids)->distinct()->pluck('user_id'),
            MediaUserState::query()->whereIn('media_item_id', $ids)->distinct()->pluck('user_id'),
            WatchCycle::query()->whereIn('media_item_id', $ids)->distinct()->pluck('user_id'),
            Follow::query()->chosenByUser()->whereIn('media_item_id', $ids)->distinct()->pluck('user_id'),
            ListItem::query()
                ->join('lists', 'lists.id', '=', 'list_items.list_id')
                ->whereIn('list_items.media_item_id', $ids)
                ->whereNotNull('lists.user_id')
                ->distinct()
                ->pluck('lists.user_id'),
        ])->flatten();

        return collect(Numbers::ints($held))->unique()->values();
    }

    /**
     * Which of these items the user holds anything on — the same holdings
     * userIds() counts, asked of one user.
     *
     * @param  Collection<int, int>  $ids
     * @return Collection<int, int>
     */
    public function heldBy(int $userId, Collection $ids): Collection
    {
        $played = Numbers::ints($this->history()->where('user_id', $userId)->whereIn('media_item_id', $ids)->distinct()->pluck('media_item_id'));

        return $this->heldBesidesHistory($userId, $ids)
            ->merge($played)
            ->unique()
            ->values();
    }

    /** Direct holdings, including plays on episodes missing from the current tree. */
    public function itemsHeldBy(int $userId): QueryBuilder
    {
        return $this->union([
            $this->history()->where('user_id', $userId)->select('media_item_id'),
            ...$this->holdingsBesidesHistory($userId, null),
        ]);
    }

    /**
     * The roots of every title the user holds anything on, as a subquery of
     * ids: a long library stays in the database, neither fetched nor sent
     * back as parameters. History is read off the projection, one row per
     * position keyed by its root, so it is not climbed episode by episode;
     * the other holdings are a few rows, climbed to their roots.
     */
    public function rootsHeldBy(int $userId): QueryBuilder
    {
        $climbed = MediaItem::query()
            ->whereIn('media_items.id', $this->union($this->holdingsBesidesHistory($userId, null)))
            ->selectRaw(AncestorSql::rootColumn('id').' as id');
        AncestorSql::join($climbed);

        return LibraryEntry::query()->where('user_id', $userId)->select('root_id as id')->toBase()
            ->union($climbed->toBase());
    }

    /**
     * The roots of every title anyone holds anything on, as rootsHeldBy(),
     * loaded: the nightly work walks them.
     *
     * @return Collection<int, int>
     */
    public function rootsHeldByAnyone(): Collection
    {
        return collect(Numbers::ints(LibraryEntry::query()->distinct()->pluck('root_id')))
            ->merge($this->hierarchy->rootIds($this->heldBesidesHistory(null, null)))
            ->unique()
            ->values();
    }

    /**
     * @param  int|null  $userId  null: anyone's
     * @param  Collection<int, int>|null  $ids  null: on any item
     * @return Collection<int, int>
     */
    private function heldBesidesHistory(?int $userId, ?Collection $ids): Collection
    {
        $held = collect($this->holdingsBesidesHistory($userId, $ids))
            ->flatMap(fn (QueryBuilder $holding): array => Numbers::ints($holding->distinct()->pluck('media_item_id')));

        return $held->unique()->values();
    }

    /**
     * Every holding but the plays, each a query of `media_item_id`: a rating,
     * favorite, open state, rewatch cycle, a bell or mute of their own, or an
     * entry on one of the user's own lists.
     *
     * @param  int|null  $userId  null: anyone's
     * @param  Collection<int, int>|null  $ids  null: on any item
     * @return non-empty-list<QueryBuilder>
     */
    private function holdingsBesidesHistory(?int $userId, ?Collection $ids): array
    {
        $holding = fn (Builder $query, string $table, string $owner): QueryBuilder => $query
            ->when($userId !== null, fn (Builder $of) => $of->where($owner, $userId))
            ->when($ids === null, fn (Builder $on) => $on->whereNotNull("{$table}.media_item_id"), fn (Builder $on) => $on->whereIn("{$table}.media_item_id", $ids))
            ->select("{$table}.media_item_id")
            ->toBase();

        return [
            $holding(Rating::query(), 'ratings', 'user_id'),
            $holding(Favorite::query(), 'favorites', 'user_id'),
            $holding(MediaUserState::query(), 'media_user_states', 'user_id'),
            $holding(WatchCycle::query(), 'watch_cycles', 'user_id'),
            $holding(Follow::query()->chosenByUser(), 'follows', 'user_id'),
            // A collection's own list belongs to no user.
            $holding(ListItem::query()->join('lists', 'lists.id', '=', 'list_items.list_id')->whereNotNull('lists.user_id'), 'list_items', 'lists.user_id'),
        ];
    }

    /**
     * @param  non-empty-list<QueryBuilder>  $queries
     */
    private function union(array $queries): QueryBuilder
    {
        $union = array_shift($queries);

        foreach ($queries as $query) {
            $union->union($query);
        }

        return $union;
    }

    /**
     * Of these roots, those nothing points at, asked of each whole tree in
     * one go: nobody holds anything in it, no list (a user's or a
     * collection's) lists it, and no bell is on it, not even one a followed
     * creator rang. That bell is on its way to a notification, so the title
     * is not one merely opened once. When the provider has withdrawn the
     * item, only a bell the user chose can keep it.
     *
     * @param  list<int>  $rootIds
     * @return list<int>
     */
    public function unreferencedOf(array $rootIds, OrphanCheck $check = OrphanCheck::Maintenance): array
    {
        // A few roots at a time: a show's episodes are many, and each level
        // of its tree is asked by its ids.
        return array_merge(...array_map(
            fn (array $chunk): array => $this->unreferencedAmong($chunk, $check),
            array_chunk($rootIds, self::ROOTS_AT_ONCE),
        ));
    }

    /**
     * @param  list<int>  $rootIds
     * @return list<int>
     */
    private function unreferencedAmong(array $rootIds, OrphanCheck $check): array
    {
        $rootOf = $this->hierarchy->treesOf($rootIds);
        $pointed = [];

        foreach (array_chunk(array_keys($rootOf), self::CHUNK) as $chunk) {
            $ids = collect($chunk);
            $bells = $check === OrphanCheck::Maintenance
                ? Numbers::ints(Follow::query()->whereIn('media_item_id', $chunk)->distinct()->pluck('media_item_id'))
                : [];

            // A withdrawn reading must survive maintenance for the next import,
            // without putting the title back on a shelf or ringing its bell.
            $corrections = DB::table('issue_read_references')->where('state', IssueReadReferenceState::Removed)
                ->whereIn('media_item_id', $chunk)->distinct()->pluck('media_item_id');
            foreach ([
                ...Numbers::ints($corrections),
                ...Numbers::ints($this->history()->whereIn('media_item_id', $chunk)->distinct()->pluck('media_item_id')),
                ...Numbers::ints(ListItem::query()->whereIn('media_item_id', $chunk)->distinct()->pluck('media_item_id')),
                ...$bells,
                ...$this->heldBesidesHistory(null, $ids)->all(),
            ] as $item) {
                $pointed[$rootOf[$item]] = true;
            }
        }

        return array_values(array_filter($rootIds, fn (int $root): bool => ! isset($pointed[$root])));
    }

    /**
     * Narrows a query of people, companies or collections to those nothing
     * in a library points at: no bell on them, no bell they back, and, for a
     * person or company, no entry on anyone's list. Whether the catalog still
     * needs one (a credit, a collection's parts) is the catalog's question.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $creators
     * @return Builder<TModel>
     */
    public function unheldCreators(Builder $creators, CreatorKind $kind): Builder
    {
        $table = $creators->getModel()->getTable();
        $column = Follow::creatorColumn($kind);
        [$pivot, $pivotColumn] = Follow::sponsorPivot($kind);

        $creators
            ->whereNotExists(fn (QueryBuilder $bells) => $bells->selectRaw('1')->from('follows')->whereColumn("follows.{$column}", "{$table}.id"))
            ->whereNotExists(fn (QueryBuilder $backing) => $backing->selectRaw('1')->from($pivot)->whereColumn("{$pivot}.{$pivotColumn}", "{$table}.id"));

        // A list entry names a person or a company; a collection is a list itself.
        if ($kind !== CreatorKind::Collection) {
            $creators->whereNotExists(fn (QueryBuilder $listed) => $listed->selectRaw('1')->from('list_items')->whereColumn("list_items.{$column}", "{$table}.id"));
        }

        return $creators;
    }

    /**
     * Nothing points at the tree: no user holds it and no collection lists
     * it. Such a title exists only because it was opened once.
     *
     * @param  Collection<int, int>  $ids  a tree, as Hierarchy::subtreeIds() gives it
     */
    public function isOrphan(Collection $ids): bool
    {
        return $this->userIds($ids)->isEmpty()
            && ! ListItem::query()->whereIn('media_item_id', $ids)->exists();
    }
}
