<?php

namespace App\Actions\Media;

use App\Catalog\MediaTypeDefinition;
use App\Catalog\MediaTypeRegistry;
use App\Enums\PlayOutcome;
use App\Library\Data\WatchStats;
use App\Library\PlayCost;
use App\Library\ReadingTime;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Support\QueryRow;
use Illuminate\Support\Facades\DB;
use stdClass;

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
    /** A tile nothing has been counted into. */
    private const NOTHING = ['amount' => 0, 'watched' => 0, 'plays' => 0, 'titles' => 0];

    public function __construct(
        private MediaTypeRegistry $types,
        private PlayCost $cost,
    ) {}

    /**
     * @return array<string, WatchStats>
     */
    public function execute(User $user): array
    {
        $stats = [];

        foreach ($this->types->titleCodes() as $code) {
            $stats[$code] = self::NOTHING;
        }

        // Counting rules: movies and episodes
        // mean COMPLETED attempts — a dropped movie is not a watched movie.
        // Progress types (games, books) count every ATTEMPT instead: the
        // title tally includes dropped and open (in progress / on hold)
        // attempts, the play tally every history entry (completed +
        // dropped). Time is what each entry cost (PlayCost); the title an
        // entry is priced against is the one the library projection files
        // the position under, so the core needs no knowledge of how deep a
        // hierarchy goes.
        [$cost, $costBindings] = $this->cost->sql();

        $plays = Play::query()
            ->where('plays.user_id', $user->id)
            ->join('media_items', 'media_items.id', '=', 'plays.media_item_id')
            ->toBase();

        // History the projection has not filed yet (an import still writing)
        // belongs to a title all the same, so it counts as one unknown title.
        $items = $this->cost->joinTitles($plays)
            ->groupBy('plays.media_item_id', 'media_items.type', 'library_entries.root_id')
            ->selectRaw('media_items.type as type, coalesce(library_entries.root_id, 0) as root_id, count(*) as attempts')
            ->selectRaw('sum(case when plays.outcome = ? then 1 else 0 end) as completions', [PlayOutcome::Completed->value])
            ->selectRaw("sum({$cost}) as amount", $costBindings);

        // Summed by the database: a long history has an episode per row, and
        // a page needs one row per type. Whether a type counts its attempts
        // or its completed plays only the registry knows, so both come back.
        $history = DB::query()
            ->fromSub($items, 'items')
            ->groupBy('type')
            ->selectRaw('type, sum(amount) as amount')
            ->selectRaw('sum(attempts) as attempts, count(*) as attempted, count(distinct root_id) as attempted_titles')
            ->selectRaw('sum(completions) as completions, sum(case when completions > 0 then 1 else 0 end) as completed')
            ->selectRaw('count(distinct case when completions > 0 then root_id end) as completed_titles')
            ->get();

        foreach ($history as $row) {
            $definition = $this->servedType($row);

            if ($definition === null) {
                continue;
            }

            [$tally, $watched, $titles] = $definition->countsEveryAttempt()
                ? ['attempts', 'attempted', 'attempted_titles']
                : ['completions', 'completed', 'completed_titles'];
            $code = $this->rootCode($definition);

            $stats[$code] ??= self::NOTHING;
            $stats[$code]['amount'] += QueryRow::int($row, 'amount');
            $stats[$code]['watched'] += QueryRow::int($row, $watched);
            $stats[$code]['plays'] += QueryRow::int($row, $tally);
            $stats[$code]['titles'] += QueryRow::int($row, $titles);
        }

        // Open attempts of progress types (reading / playing / paused): the
        // session counter feeds the amount tally, and a title without any
        // history entry yet still counts as a title.
        $open = MediaUserState::query()
            ->where('media_user_states.user_id', $user->id)
            ->join('media_items', 'media_items.id', '=', 'media_user_states.media_item_id')
            ->toBase()
            ->groupBy('media_items.type')
            ->selectRaw('media_items.type as type, sum(coalesce(media_user_states.progress, 0)) as amount')
            ->selectRaw('sum(case when exists (select 1 from plays where plays.user_id = media_user_states.user_id and plays.media_item_id = media_user_states.media_item_id) then 0 else 1 end) as fresh')
            ->get();

        foreach ($open as $row) {
            $definition = $this->servedType($row);

            if ($definition === null) {
                continue;
            }

            $code = $this->rootCode($definition);

            $stats[$code] ??= self::NOTHING;
            $stats[$code]['amount'] += QueryRow::int($row, 'amount');

            if ($definition->progressUnit !== null) {
                $fresh = QueryRow::int($row, 'fresh');

                $stats[$code]['watched'] += $fresh;
                $stats[$code]['titles'] += $fresh;
            }
        }

        $reading = new ReadingTime($user->preferences);
        $tiles = [];

        foreach ($stats as $code => $tile) {
            $tiles[$code] = new WatchStats(...$tile, estimatedMinutes: $reading->of($this->types->get($code)->progressUnit, $tile['amount']));
        }

        return $tiles;
    }

    /** Null for a type whose module the instance switched off: it has no tile to count into. */
    private function servedType(stdClass $row): ?MediaTypeDefinition
    {
        $type = QueryRow::text($row, 'type');

        return $this->types->has($type) ? $this->types->get($type) : null;
    }

    private function rootCode(MediaTypeDefinition $definition): string
    {
        $lineage = $this->types->lineage($definition->code);

        return $lineage[array_key_last($lineage)]->code;
    }
}
