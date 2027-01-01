<?php

namespace App\Actions\Media;

use App\Accounts\UserCalendar;
use App\Catalog\MediaTypeDefinition;
use App\Catalog\MediaTypeRegistry;
use App\Enums\PlayOutcome;
use App\Library\Data\WatchStats;
use App\Library\PlayCost;
use App\Library\ReadingTime;
use App\Library\UndatedIssueReads;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Support\QueryRow;
use App\Support\StoredTime;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Watch-time statistics for the dashboard tiles (reading estimated as time
 * beside its own unit, at the user's pace), keyed by
 * ROOT type code ('show', 'movie'): watch time = plays × runtime, unique
 * watched items, total plays and the number of distinct root titles. An item
 * whose own runtime is missing is priced at the one its hierarchy declares —
 * the same rule the progress bars quote, so the tile and the bar never tell
 * two stories about the same hours.
 */
final readonly class BuildWatchStats
{
    public function __construct(
        private MediaTypeRegistry $types,
        private PlayCost $cost,
    ) {}

    /**
     * @return array<string, WatchStats>
     */
    public function execute(User $user): array
    {
        $reading = new ReadingTime($user->preferences);
        $tiles = [];

        foreach ($this->types->titleCodes() as $code) {
            $tiles[$code] = new WatchStats(0, 0, 0, 0, $reading->of($this->types->get($code)->progressUnit, 0));
        }

        // A series may have both a frozen counter and individual readings.
        // Count distinct titles and parts only after combining the sources.
        $totals = DB::query()->fromSub($this->counted($this->entries($user)), 'items')
            ->groupBy('type')
            ->selectRaw('type, sum(amount) as amount, sum(recorded * counted) as plays')
            ->selectRaw('count(distinct case when counted = 1 then item_id end) as watched')
            ->selectRaw('count(distinct case when counted = 1 then root_id end) as titles')
            ->get();

        foreach ($totals as $row) {
            $type = QueryRow::text($row, 'type');

            if (! $this->types->has($type)) {
                continue;
            }

            // An import may still be filing a part under its title. Its
            // registered root type is known even before the projection runs.
            $lineage = $this->types->lineage($type);
            $root = $lineage[array_key_last($lineage)];
            $tile = $tiles[$root->code] ?? new WatchStats(0, 0, 0, 0);
            $amount = $tile->amount + QueryRow::int($row, 'amount');
            $tiles[$root->code] = new WatchStats(
                amount: $amount,
                watched: $tile->watched + QueryRow::int($row, 'watched'),
                plays: $tile->plays + QueryRow::int($row, 'plays'),
                titles: $tile->titles + QueryRow::int($row, 'titles'),
                estimatedMinutes: $reading->of($root->progressUnit, $amount),
            );
        }

        return $tiles;
    }

    private function entries(User $user): Builder
    {
        $history = $this->history($user);
        $open = $this->open($user);
        $series = array_filter($this->types->all(), fn (MediaTypeDefinition $type): bool => $type->hasIssues());

        if ($series !== []) {
            // Only undated reads without a closed attempt replace an open
            // counter. The user may have started again after finishing.
            $reads = $this->undatedIssues($user)->whereIn('series.type', array_keys($series));
            $open->whereNotIn('media_user_states.media_item_id', (clone $reads)->select('series.id'));
            $history->unionAll($reads);
        }

        return $history->unionAll($open);
    }

    /** A hold or drop on a series only counts if it carries a reading counter. */
    private function counted(Builder $entries): Builder
    {
        $counts = ['completed = 1'];
        $bindings = [];

        foreach ($this->types->all() as $definition) {
            if ($definition->countsEveryAttempt()) {
                $counts[] = $definition->playable ? 'item_type = ?' : '(item_type = ? and amount > 0)';
                $bindings[] = $definition->code;
            }
        }

        return DB::query()->fromSub($entries, 'entries')
            ->selectRaw('*, case when '.implode(' or ', $counts).' then 1 else 0 end as counted', $bindings);
    }

    private function history(User $user): Builder
    {
        [$cost, $bindings] = $this->cost->sql();

        $calendar = UserCalendar::of($user);
        $plays = Play::query()->onCalendar($calendar)
            ->where('plays.user_id', $user->id)
            ->where(fn (EloquentBuilder $query) => $query->whereNull('plays.calendar_at')
                ->orWhere('plays.calendar_at', '<', StoredTime::of($calendar->today()->addDay()->startOfDay())))
            ->join('media_items', 'media_items.id', '=', 'plays.media_item_id')
            ->toBase();

        return $this->cost->joinTitles($plays)
            ->selectRaw('coalesce(roots.type, media_items.type) as type')
            ->selectRaw('coalesce(roots.id, case when media_items.parent_id is null then media_items.id else 0 end) as root_id')
            ->selectRaw('media_items.type as item_type, media_items.id as item_id, 1 as recorded')
            ->selectRaw('case when plays.outcome = ? then 1 else 0 end as completed', [PlayOutcome::Completed->value])
            ->selectRaw("{$cost} as amount", $bindings);
    }

    /** An open attempt contributes progress but has no history entry yet. */
    private function open(User $user): Builder
    {
        return MediaUserState::query()
            ->where('media_user_states.user_id', $user->id)
            ->join('media_items', 'media_items.id', '=', 'media_user_states.media_item_id')
            ->toBase()
            ->selectRaw('media_items.type, media_items.id as root_id, media_items.type as item_type, media_items.id as item_id')
            ->selectRaw('0 as recorded, 0 as completed, coalesce(media_user_states.progress, 0) as amount');
    }

    /** The counter on a dated attempt already includes its mapped issues. */
    private function undatedIssues(User $user): Builder
    {
        return UndatedIssueReads::unlinked()
            ->join('media_items as series', 'series.id', '=', 'parts.parent_id')
            ->where('reads.user_id', $user->id)
            ->selectRaw('series.type, series.id as root_id, parts.type as item_type, parts.id as item_id')
            ->selectRaw('0 as recorded, 1 as completed, 1 as amount');
    }
}
