<?php

namespace App\Library;

use App\Accounts\UserCalendar;
use App\Catalog\Data\CascadeLeaf;
use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\MediaSummary;
use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeRegistry;
use App\Enums\PlayOutcome;
use App\Enums\PositionStatus;
use App\Library\Data\EpisodePointer;
use App\Library\Data\HistoryFacts;
use App\Library\Data\HistoryState;
use App\Library\Data\ReadingProgress;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Support\StoredTime;
use Carbon\CarbonImmutable;

/**
 * Works out what a user's history makes of a set of persisted positions,
 * from what {@see HistoryFactsQuery} reads. A container's status (season or
 * show watched) is derived from its leaves, so a play moves every level
 * above it.
 */
final readonly class LibraryStateCalculator
{
    public function __construct(
        private MediaTypeRegistry $types,
        private HistoryFactsQuery $facts,
        private IssueReadings $issues,
        private IssuePreview $preview,
        private Hierarchy $hierarchy,
    ) {}

    /**
     * @param  iterable<MediaItem>  $items
     * @return array<int, HistoryState> by item id
     */
    public function compute(User $user, iterable $items): array
    {
        $byId = [];

        foreach ($items as $item) {
            $byId[$item->id] = $item;
        }

        $series = array_filter($byId, fn (MediaItem $item): bool => $this->types->hasIssues($item->type));
        $counters = $this->issues->unindexed($user, array_keys($series));
        $facts = $this->facts->of($user, $byId, array_keys($counters));
        $settlement = $facts->settlement();

        // Per container: its first gap. Per root besides: whether anything
        // was played at all (a fresh show must not mark its seasons in
        // progress) — or a new cycle was started, which is setting out to
        // watch it again before the first episode of it is.
        $gaps = [];
        $started = [];

        foreach ($facts->leaves as $containerId => $leaves) {
            $gaps[$containerId] = $settlement->firstGap($leaves);
            $started[$containerId] = $facts->cycleOfRoot($containerId) > 1
                || collect($leaves)->contains(fn (CascadeLeaf $leaf): bool => isset($facts->current[$leaf->id]));
        }

        $states = $this->counterStates($user, array_diff_key($counters, $facts->cycles), $facts);
        foreach (array_diff_key($byId, $states) as $id => $item) {
            $states[$id] = $this->types->get($item->type)->playable
                ? $this->playableState($item, $facts)
                : $this->containerState($item, $facts, $settlement, $gaps, $started);
        }

        return $states;
    }

    /**
     * A legacy counter is also the first cycle's summary until a complete list exists.
     *
     * @param  array<int, array{read: int, total: ?int, play: ?Play}>  $counters
     * @return array<int, HistoryState>
     */
    public function counterStates(User $user, array $counters, ?HistoryFacts $facts = null): array
    {
        $calendar = UserCalendar::of($user);
        $states = [];
        foreach ($counters as $id => ['read' => $count, 'total' => $total, 'play' => $last]) {
            $state = new HistoryState(
                watched: $last?->outcome === PlayOutcome::Completed,
                watchedAt: $last?->outcome === PlayOutcome::Completed ? $last->date_precision->shown($last->watched_at, $calendar) : null,
                droppedAt: $this->moment($facts->drops[$id] ?? null),
                status: $facts === null ? null : $this->containerStatus($id, $facts),
                progress: $count ?: null,
            );
            $states[$id] = $state->withReading(new ReadingProgress($total === null ? $count : min($count, $total), $total));
        }

        return $states;
    }

    /**
     * Apply release dates to the projection when one exists. A prefix is
     * meaningful only before the first complete reading order is stored.
     *
     * @param  list<IssueEntry>  $index
     * @return array<string, HistoryState>
     */
    public function preview(User $user, MediaSummary $comic, array $index, HistoryState $state, ?MediaItem $series = null): array
    {
        $today = UserCalendar::of($user)->today();
        if ($series !== null && $series->listedChildren()->exists()) {
            $visible = $this->preview->projected($user, $series, $index, $today);
            if ($visible === null) {
                return [];
            }

            return [$comic->key() => $state->withReading($visible)];
        }

        $available = $read = 0;
        $next = null;
        $preview = [];
        $type = $this->types->get($comic->type)->childType;
        if ($type === null) {
            return [];
        }

        $prefix = $state->progress ?? ($state->watched ? count($index) : 0);
        foreach ($index as $position => $issue) {
            $ref = $comic->ref.':'.$issue->id;
            $wasRead = $position < $prefix;
            if ($wasRead) {
                $preview[MediaSummary::keyOf($type, $ref)] = new HistoryState(watched: true);
            }
            if (! MediaItem::airedBy($issue->releaseDate, null, $today, $issue->number)) {
                continue;
            }

            $available++;
            if ($wasRead) {
                $read++;
            } else {
                $next ??= new EpisodePointer($type, $ref, $issue->title, $position + 1, null, $issue->number);
            }
        }

        $preview[$comic->key()] = $state->withReading(new ReadingProgress($read, $available, $next));

        return $preview;
    }

    /**
     * A film, a game, an episode: its own plays decide it.
     */
    private function playableState(MediaItem $item, HistoryFacts $facts): HistoryState
    {
        $history = $facts->history[$item->id] ?? null;
        $current = $facts->current[$item->id] ?? null;

        // The drop still closes the current attempt only while nothing is
        // open on top of it: an attempt open there was started over from it,
        // and its completion stands beside the drop rather than reopening it.
        // The hours a closing drop froze ride along, so finishing it counts them.
        $latestDropped = ($current?->latestIsDrop() ?? false) && ! isset($facts->openStates[$item->id]);
        $plays = $history->completions ?? 0;

        return new HistoryState(
            watched: ($current->completions ?? 0) > 0,
            watchedAt: $this->moment($history?->lastWatchedAt),
            droppedAt: $this->moment($current?->lastDroppedAt),
            plays: $plays,
            played: $history !== null,
            cycle: $facts->cycleOf($item),
            completedCycles: $plays,
            // The displayed status prefers the open state; with none, the
            // drop IS the current relationship until a play reopens the attempt.
            status: $this->openStatus($item->id, $facts) ?? ($latestDropped ? PositionStatus::Dropped : null),
            progress: $facts->openStates[$item->id]->progress ?? null,
            // Real recorded cost across completions (games: minutes) — keeps
            // the total playtime visible after completing.
            playedAmount: $history?->totalAmount,
            droppedAmount: $latestDropped ? $current->droppedAmount : null,
            latestDropped: $latestDropped,
        );
    }

    /**
     * A show or a season: its leaves decide it, read in the cycle its root is
     * in now.
     *
     * @param  array<int, array{leaf: CascadeLeaf, position: int}|null>  $gaps
     * @param  array<int, bool>  $started
     */
    private function containerState(MediaItem $item, HistoryFacts $facts, Settlement $settlement, array $gaps, array $started): HistoryState
    {
        $leaves = $facts->leaves[$item->id] ?? [];
        $aired = array_values(array_filter($leaves, fn (CascadeLeaf $leaf): bool => $leaf->aired));
        $completed = fn (CascadeLeaf $leaf): bool => $settlement->watched($leaf->id);

        // Settled = any entry of its own, or inside a skipped season.
        // Settling moves the gap on and can finish a show, but it is not
        // watching: the "X of Y" counter reports episodes really watched, so
        // a show abandoned at 25 keeps reading 25 of 79 however its remaining
        // seasons were settled. The denominator stays the aired total.
        $settled = fn (CascadeLeaf $leaf): bool => $settlement->settles($leaf->id, $leaf->parentId);
        $unsettled = array_values(array_filter($aired, fn (CascadeLeaf $leaf): bool => ! $settled($leaf)));
        $watchedLeaves = array_values(array_filter($aired, $completed));

        $watchedEpisodes = count($watchedLeaves);
        $parents = self::parents($aired);
        $watched = $settlement->completes($parents);
        $rootId = $facts->rootIdOf($item);

        // What the progress bar's hint reads, in the scope of THIS container:
        // a season page counts its own episodes, a show page all of them.
        // Settled without a completion is a skip — the grey holes in the bar —
        // and the two runtimes price the episodes on either side of where the
        // user stands. An episode the provider left without a runtime costs
        // what the show declares an episode costs, exactly as the dashboard
        // tiles price it.
        $default = $item->runtime ?? $facts->roots[$rootId]->runtime ?? 0;

        // In progress: own plays, or the root's first gap sits inside this
        // container (season 1 done → season 2 is 0/N in progress). A show is
        // also being watched when all it holds in this cycle is a special:
        // the side trip moves none of its counters, but it is not untouched.
        $rootGap = ($started[$rootId] ?? false) ? ($gaps[$rootId] ?? null) : null;
        $containsGap = $rootGap !== null && collect($leaves)->contains(fn (CascadeLeaf $leaf): bool => $leaf->id === $rootGap['leaf']->id);
        $sideTrip = $rootId === $item->id && isset($facts->sideTrips[$item->id]);
        $inProgress = ! $watched && ($watchedEpisodes > 0 || $containsGap || $sideTrip);
        $gap = $gaps[$item->id] ?? null;

        // Specials (season 0) stand outside the show's progression — so they
        // get none of their own either: no counters, no progress bar, never
        // "in progress". Watching them is a deliberate side trip, not a progression to
        // finish. Completing all of them still reads as watched, and the
        // pointer survives so the explicit "watch the next one" action knows
        // where it stands.
        $progression = ! $this->hierarchy->isSpecials($item);
        $inProgress = $inProgress && $progression;

        // Even a season with its own status needs the show's for the card
        // to explain which status a resume would clear.
        $status = $this->containerStatus($item->id, $facts);
        if ($this->types->hasIssues($item->type) && $watched && $status === PositionStatus::InProgress) {
            $status = null;
        }
        $rootStatus = $rootId === $item->id ? null : $this->containerStatus($rootId, $facts);
        $statusInherited = false;

        if ($rootStatus !== null && $inProgress) {
            $inProgress = false;

            // A season holding only the next-episode pointer was never
            // started. A started season's own skip or hold takes priority.
            if ($watchedEpisodes > 0 && $status === null) {
                $statusInherited = true;
                $status = $rootStatus;
            }
        }

        $statusOwnerId = $statusInherited ? $rootId : $item->id;

        $issueCount = $this->types->hasIssues($item->type) && $watchedEpisodes > 0 ? $watchedEpisodes : null;

        return new HistoryState(
            watched: $watched,
            watchedAt: $this->moment($this->latest(array_map(fn (CascadeLeaf $leaf): ?string => $facts->current[$leaf->id]->lastWatchedAt ?? null, $leaves))),
            droppedAt: $status === PositionStatus::Dropped ? $this->moment($facts->drops[$statusOwnerId] ?? null) : null,
            plays: array_sum(array_map(fn (CascadeLeaf $leaf): int => $facts->history[$leaf->id]->completions ?? 0, $leaves)),
            cycle: $facts->cycleOf($item),
            completedCycles: $facts->completedCycles($parents),
            status: $status,
            rootStatus: $rootStatus,
            statusInherited: $statusInherited,
            progress: $issueCount ?? $facts->openStates[$item->id]->progress ?? null,
            droppedAmount: $status === PositionStatus::Dropped ? $issueCount : null,
            watchedEpisodes: $progression ? $watchedEpisodes : null,
            airedEpisodes: $progression ? count($aired) : null,
            remainingEpisodes: $progression ? count($unsettled) : null,
            skippedEpisodes: $progression ? count($aired) - count($unsettled) - $watchedEpisodes : null,
            remainingMinutes: $progression ? $this->runtimeSum($unsettled, $default) : null,
            watchedMinutes: $progression ? $this->runtimeSum($watchedLeaves, $default) : null,
            // The gap carries the same two numbers an Up Next card does —
            // which aired episode is next, and how many are still unsettled
            // behind it — so every shelf words a show's progress alike.
            position: $gap['position'] ?? null,
            nextEpisodeId: $gap === null ? null : $gap['leaf']->id,
            nextEpisode: $gap === null ? null : EpisodePointer::to($gap['leaf']),
            inProgress: $inProgress,
            progression: $progression,
            segments: $progression ? $settlement->segments($aired) : null,
        );
    }

    /** A hold can be imported over a past drop in the same cycle. */
    private function containerStatus(int $itemId, HistoryFacts $facts): ?PositionStatus
    {
        return $this->openStatus($itemId, $facts) ?? (array_key_exists($itemId, $facts->drops) ? PositionStatus::Dropped : null);
    }

    private function openStatus(int $itemId, HistoryFacts $facts): ?PositionStatus
    {
        $open = ($facts->openStates[$itemId] ?? null)?->status;

        return $open === null ? null : PositionStatus::ofOpen($open);
    }

    /**
     * @param  list<CascadeLeaf>  $leaves
     * @return array<int, int|null> leaf id => its parent's id
     */
    private static function parents(array $leaves): array
    {
        $parents = [];

        foreach ($leaves as $leaf) {
            $parents[$leaf->id] = $leaf->parentId;
        }

        return $parents;
    }

    /**
     * Total runtime of the given episodes; the ones the provider left without
     * one cost `$default` — the length the show declares for an episode.
     *
     * @param  list<CascadeLeaf>  $leaves
     */
    private function runtimeSum(array $leaves, int $default): int
    {
        return array_sum(array_map(fn (CascadeLeaf $leaf): int => ($leaf->runtime ?? 0) > 0 ? (int) $leaf->runtime : $default, $leaves));
    }

    /**
     * @param  list<string|null>  $moments
     */
    private function latest(array $moments): ?string
    {
        $moments = array_filter($moments);

        return $moments === [] ? null : max($moments);
    }

    /**
     * A stored moment as an instant. Plays are stored in the instance
     * timezone (APP_TIMEZONE, UTC by default); the client shows them in the
     * viewer's.
     */
    private function moment(?string $moment): ?CarbonImmutable
    {
        return $moment === null ? null : StoredTime::read($moment);
    }
}
