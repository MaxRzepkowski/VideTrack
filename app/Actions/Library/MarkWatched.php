<?php

namespace App\Actions\Library;

use App\Accounts\UserCalendar;
use App\Catalog\Hierarchy;
use App\Catalog\IssueCatalog;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProgressTotals;
use App\Enums\PlayOutcome;
use App\Library\AttemptPolicy;
use App\Library\Attempts;
use App\Library\EarlierEpisodes;
use App\Library\EarlierParts;
use App\Library\Events\PlayRecorded;
use App\Library\IssueReadings;
use App\Library\MutationContext;
use App\Library\WatchCycleResolver;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Support\Numbers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * The downward mark cascade, attempt-model flavored. A
 * playable position with a completed latest attempt in the active cycle gains
 * one more play (marking again IS the rewatch); a latest DROPPED attempt in
 * that cycle is the attempt this completion finishes — "dropped, then
 * finished" stays one history entry, replaced in place — unless the
 * completion asks for a new attempt beside it, or one was started over from
 * the drop, which the completion closes. A container creates plays
 * only for its unsettled aired playable descendants in the active cycle:
 * already watched ones are never duplicated, skipped episodes and episodes
 * of skipped seasons stay deliberately settled.
 */
final readonly class MarkWatched
{
    /** Nine bound values per entry, including the default precision and timestamps. */
    private const INSERT_BATCH = 100;

    public function __construct(
        private RememberUndoneDrops $remember,
        private CaptureIssueReads $capture,
        private MediaTypeRegistry $types,
        private Hierarchy $hierarchy,
        private WatchCycleResolver $cycles,
        private Attempts $attempts,
        private ProgressTotals $totals,
        private MutationContext $mutations,
        private IssueReadings $issues,
        private IssueCatalog $catalog,
        private EarlierEpisodes $episodes,
    ) {}

    /**
     * @param  int|null  $amount  real cost of this completion in the type's
     *                            progress unit (games: minutes played); when
     *                            omitted, a title read to its end counts its
     *                            whole length, and anything else the counter
     *                            of the attempt it closes.
     * @param  EarlierParts|null  $earlier  what becomes of the parts before a
     *                                      playable one; left alone unless told
     * @return int number of plays created or completed in place
     */
    public function execute(
        User $user,
        MediaItem $item,
        WatchedAt $watchedAt,
        ?int $amount = null,
        AttemptPolicy $policy = AttemptPolicy::ReopenDropped,
        ?EarlierParts $earlier = null,
    ): int {
        $earlier ??= EarlierParts::leave();
        $cards = $this->types->hasIssues($item->type) ? $this->catalog->complete($item) : [];

        if ($earlier->skipped > 0 && $this->issues->prepareOpeningGap($user, $item) !== $earlier->skipped) {
            $earlier = EarlierParts::leave();
        }

        // The read of the latest attempt, the play write, and the up-chain
        // resume are one unit — a mid-sequence failure must not leave a play
        // without its state/drop cleanup.
        return DB::transaction(function () use ($user, $item, $watchedAt, $amount, $policy, $earlier, $cards): int {
            if ($cards !== []) {
                $this->catalog->refresh($item, $cards);
            }

            return $this->run($user, $item, $watchedAt, $amount, $policy, $earlier);
        });
    }

    private function run(
        User $user,
        MediaItem $item,
        WatchedAt $watchedAt,
        ?int $amount,
        AttemptPolicy $policy,
        EarlierParts $earlier,
    ): int {
        $chain = $this->hierarchy->ancestry($item);
        $root = $chain[count($chain) - 1];
        $cycleId = $this->cycles->activeFor($user, $root)?->id;
        $definition = $this->types->get($item->type);

        $this->capture->execute($user, $root, $cycleId);

        if ($definition->playable) {
            $at = $watchedAt->of($item, $user);

            $before = $this->recordEarlier($user, $item, $root, $cycleId, $watchedAt, $earlier);

            $latest = $this->attempts->latest($user, $item, $cycleId);

            $reopens = $policy !== AttemptPolicy::NewAttempt
                && $latest?->outcome === PlayOutcome::Dropped
                && ! $this->attempts->startedOverFrom($user, $item, $latest);

            if ($reopens) {
                // Reopen & complete the same attempt: the drop was a stage of
                // this attempt, not a fact of its own. Nothing is open on top
                // of it, so its frozen hours are the attempt's unless an
                // explicit total is given or the counter starts fresh.
                $this->remember->execute($user, [$latest]);
                $latest->update([
                    'outcome' => PlayOutcome::Completed,
                    // The completion is what this traffic reports; the drop it
                    // replaces came from wherever it came.
                    'source' => $this->mutations->current()->value(),
                    ...Attempts::redated($latest, $at, UserCalendar::of($user)),
                    'amount' => $definition->progressUnit === null
                        ? null
                        : $amount ?? $this->totals->of($item) ?? ($policy === AttemptPolicy::ReopenDropped ? Attempts::counted($latest->amount) : null),
                ]);

                $play = $latest;
            } else {
                $play = Play::query()->create([
                    'user_id' => $user->id,
                    'media_item_id' => $item->id,
                    'watch_cycle_id' => $cycleId,
                    'watched_at' => $at,
                    'outcome' => PlayOutcome::Completed,
                    'source' => $this->mutations->current()->value(),
                    'amount' => $definition->progressUnit === null
                        ? null
                        : ($amount ?? $this->totals->of($item) ?? $this->accumulatedProgress($user, $item)),
                ]);
            }

            $this->resumeAttempts($user, $item, $chain, $cycleId);

            $this->announce($user, $item, $root, [...$before, $play]);

            return 1 + ($earlier->marked ? count($before) : 0);
        }

        $today = UserCalendar::of($user)->today();
        $aired = $this->hierarchy->playableLeaves($item)->filter(
            fn (MediaItem $leaf) => $leaf->hasAired($today)
        );

        // ANY entry settles a leaf — a skipped episode stays skipped when its
        // season or show is marked watched — and so do skipped seasons
        // between the item and its leaves. Marking a skipped season itself is
        // the explicit override: its own drop no longer holds.
        $settlement = $this->attempts->settlement($user, Attempts::parents($aired), $cycleId, $root)->withoutDropOf($item->id);

        $moments = [];
        foreach ($aired as $leaf) {
            if (! $settlement->settles($leaf->id, $leaf->parent_id)) {
                $moments[$leaf->id] = $watchedAt->of($leaf, $user);
            }
        }

        $plays = $this->recordParts($user, $cycleId, PlayOutcome::Completed, $moments);
        if ($plays !== []) {
            $this->resumeAttempts($user, $item, $chain, $cycleId);
            $this->announce($user, $item, $root, $plays);
        }

        return count($plays);
    }

    /**
     * The parts before the completed one, closed along with it: the episodes
     * of a show watched up to here, each dated as this one was asked to be,
     * or the issues a reader skips.
     *
     * @return list<Play>
     */
    private function recordEarlier(User $user, MediaItem $item, MediaItem $root, ?int $cycleId, WatchedAt $watchedAt, EarlierParts $earlier): array
    {
        if ($earlier->marked) {
            $ids = array_column($this->episodes->before($user, $item, $root), 'id');
            $moments = array_fill_keys($ids, null);
            foreach (MediaItem::query()->whereIntegerInRaw('id', $ids)->get() as $episode) {
                $moments[$episode->id] = $watchedAt->of($episode, $user);
            }

            return $this->recordParts($user, $cycleId, PlayOutcome::Completed, $moments);
        }

        $gap = $earlier->skipped > 0 ? $this->issues->openingGap($user, $item) : [];

        return count($gap) === $earlier->skipped
            ? $this->recordParts($user, $cycleId, PlayOutcome::Dropped, array_fill_keys($gap, $watchedAt->of($item, $user)))
            : [];
    }

    /**
     * RETURNING identifies the exact rows even when several readings share
     * a timestamp. Preserve traversal order for consumers of the one event.
     *
     * @param  array<int, CarbonImmutable|null>  $moments  item id => time, null when it is not known
     * @return list<Play>
     */
    private function recordParts(User $user, ?int $cycleId, PlayOutcome $outcome, array $moments): array
    {
        $plays = [];
        foreach (array_chunk($moments, self::INSERT_BATCH, true) as $batch) {
            $rows = [];
            foreach ($batch as $id => $at) {
                $rows[] = [
                    'user_id' => $user->id,
                    'media_item_id' => $id,
                    'watch_cycle_id' => $cycleId,
                    'watched_at' => $at,
                    'outcome' => $outcome,
                    'source' => $this->mutations->current()->value(),
                ];
            }

            $query = Play::query();
            $inserted = $query->toBase()->insertReturning($query->fillForInsert($rows));
            $byItem = $query->hydrate($inserted->all())->keyBy('media_item_id')->all();
            foreach (array_keys($batch) as $id) {
                $plays[] = $byItem[$id];
            }
        }

        return $plays;
    }

    /**
     * One event for the whole cascade: marking a show watched can close
     * hundreds of episodes, and that is one intent, not hundreds of facts.
     *
     * @param  list<Play>  $plays
     */
    private function announce(User $user, MediaItem $item, MediaItem $root, array $plays): void
    {
        Event::dispatch(PlayRecorded::of($user->id, $this->mutations->current(), $item, $root, $plays));
    }

    /**
     * Session progress accumulated on the item so far (flat progress types),
     * read before resumeAttempts() deletes the state row.
     */
    private function accumulatedProgress(User $user, MediaItem $item): ?int
    {
        return Attempts::counted(Numbers::int(MediaUserState::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $item->id)
            ->value('progress')));
    }

    /**
     * A play settles attempts up the chain: open states on the item and its
     * root clear (watching IS resuming), the acted-on container and the root
     * lose their dropped play (that attempt is open again — history holds
     * only closed attempts), and an intermediate season's drop clears once
     * the season becomes fully watched (it cannot be completed AND dropped).
     * A playable item's own dropped plays are never touched here — reopening
     * those is the explicit in-place completion above.
     *
     * @param  list<MediaItem>  $chain
     */
    private function resumeAttempts(User $user, MediaItem $item, array $chain, ?int $cycleId): void
    {
        $root = $chain[count($chain) - 1];

        MediaUserState::query()
            ->where('user_id', $user->id)
            ->whereIn('media_item_id', array_unique([$item->id, $root->id]))
            ->delete();

        $containers = collect($chain)->filter(
            fn (MediaItem $node) => ! $this->types->get($node->type)->playable
        );

        $drops = Play::query()
            ->where('user_id', $user->id)
            ->where('outcome', PlayOutcome::Dropped->value)
            ->whereIn('media_item_id', $containers->pluck('id'))
            ->forCurrentAttempt()
            ->inCycle($cycleId)
            ->get();

        if ($drops->isEmpty()) {
            return;
        }

        $lifted = [$item->id, $root->id];
        $between = $containers->whereNotIn('id', $lifted)->whereIn('id', $drops->pluck('media_item_id'));
        foreach ($between as $container) {
            if ($this->attempts->fullyWatched($user, $container, $cycleId)) {
                $lifted[] = $container->id;
            }
        }

        $removed = $drops->whereIn('media_item_id', $lifted);
        if ($removed->isNotEmpty()) {
            $this->remember->execute($user, $removed, $root);
            Play::query()->whereKey($removed->modelKeys())->delete();
        }
    }
}
