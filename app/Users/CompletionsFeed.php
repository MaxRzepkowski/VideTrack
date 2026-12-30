<?php

namespace App\Users;

use App\Accounts\UserCalendar;
use App\Catalog\AncestorSql;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ReaderTitleSql;
use App\Enums\PlayOutcome;
use App\Models\LibraryEntry;
use App\Models\Play;
use App\Models\User;
use App\Support\PageInfo;
use App\Support\QueryRow;
use App\Users\Data\ActivityFilters;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;

/**
 * The history panel sorted by times finished: one card per position, counted
 * by the library projection. Without a type the positions are the ones a
 * play is logged on — films, episodes, games — so an episode watched again
 * shows as itself; picking a show or a season lists those, counted by their
 * full cycles.
 *
 * The date range picks the positions, it does not cut the count: one is
 * listed when it was finished, or had something below it finished, inside
 * the range, and still shows every time it was finished.
 */
final readonly class CompletionsFeed
{
    public function __construct(
        private MediaTypeRegistry $types,
        private TitleFilters $titles,
        private ViewerDays $days,
    ) {}

    /**
     * Each position comes with when it was last finished — for a show or a
     * season, when one of its parts last was: no cycle's own finish is kept.
     *
     * @return array{entries: list<array{entry: LibraryEntry, at: CarbonImmutable|null}>, pagination: PageInfo}
     */
    public function page(User $user, User $viewer, ActivityFilters $filters, int $page, UserCalendar $calendar): array
    {
        $playable = $filters->type === null || $this->types->get($filters->type)->playable;

        $query = LibraryEntry::query()
            ->everFinished()
            ->where('library_entries.user_id', $user->id)
            ->join('media_items', 'media_items.id', '=', 'library_entries.media_item_id')
            ->select('library_entries.*');

        if ($filters->type === null) {
            $query->whereIn('media_items.type', $this->types->playableCodes());
        } else {
            $query->where('media_items.type', $filters->type);
        }

        // A projection holds no date precision. Take the latest finish on
        // this calendar, including parts only when listing containers.
        $last = $playable
            ? Play::query()->onCalendar($calendar)
                ->where('user_id', $user->id)->where('outcome', PlayOutcome::Completed)
                ->groupBy('media_item_id')->selectRaw('media_item_id as position_id, max(calendar_at) as last_finished_at')
            : $this->lastFinishes($user, $calendar);
        $query->leftJoinSub($last, 'last_finishes', 'last_finishes.position_id', '=', 'media_items.id')
            ->addSelect('last_finishes.last_finished_at');

        if ($filters->from !== null || $filters->to !== null) {
            $finished = $this->finishes($user, $calendar);
            $this->days->apply($finished, 'plays.calendar_at', $filters, $calendar);

            // A finish counts for the finished position and the two above it.
            $query->where(function (Builder $sub) use ($finished): void {
                foreach (AncestorSql::levels('id') as $column) {
                    $sub->orWhereIn('media_items.id', (clone $finished)->select($column));
                }
            });
        }

        // What the viewer already rated or listed hides, on anyone's panel.
        $this->titles->apply($query, $viewer, $filters, 'media_items.id', []);

        $query->orderBy('library_entries.completed_cycles', $filters->dir->value)
            ->orderByDesc('last_finished_at');
        ReaderTitleSql::order($query, App::getLocale());
        $paginator = $query->orderBy('library_entries.id')
            ->paginate(ActivityFeed::PER_PAGE, page: $page);

        $entries = $paginator->getCollection();
        $entries->load('mediaItem.parent.parent');

        return [
            'entries' => array_values(array_map(
                fn (LibraryEntry $entry): array => ['entry' => $entry, 'at' => QueryRow::momentOrNull($entry, 'last_finished_at')],
                $entries->all(),
            )),
            'pagination' => new PageInfo($paginator->currentPage(), max(1, $paginator->lastPage()), $paginator->total()),
        ];
    }

    /**
     * The user's completed plays, each joined to the position it finished
     * and the two above it.
     *
     * @return Builder<Play>
     */
    private function finishes(User $user, UserCalendar $calendar): Builder
    {
        $finishes = Play::query()->onCalendar($calendar)
            ->where('plays.user_id', $user->id)
            ->where('plays.outcome', PlayOutcome::Completed->value)
            ->join('media_items', 'media_items.id', '=', 'plays.media_item_id');

        AncestorSql::join($finishes);

        return $finishes;
    }

    /** Per position: the last time it, or anything below it, was finished. */
    private function lastFinishes(User $user, UserCalendar $calendar): QueryBuilder
    {
        $levels = array_map(
            fn (string $column): QueryBuilder => $this->finishes($user, $calendar)->toBase()->select(["{$column} as position_id", 'plays.calendar_at as finished_at']),
            AncestorSql::levels('id'),
        );

        $union = array_shift($levels);

        foreach ($levels as $level) {
            $union->unionAll($level);
        }

        return DB::query()
            ->fromSub($union, 'finishes')
            ->select('position_id')
            ->selectRaw('max(finished_at) as last_finished_at')
            ->groupBy('position_id');
    }
}
