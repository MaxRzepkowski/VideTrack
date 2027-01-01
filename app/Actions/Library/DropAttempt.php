<?php

namespace App\Actions\Library;

use App\Accounts\UserCalendar;
use App\Catalog\Data\SubtreeNode;
use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeRegistry;
use App\Enums\PlayOutcome;
use App\Exceptions\NoOpenAttempt;
use App\Library\Attempts;
use App\Library\Events\PlayRecorded;
use App\Library\MutationContext;
use App\Library\WatchCycleResolver;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Closes the current attempt as dropped — a dated history entry, not a
 * sticky flag. An open attempt drops: no history yet (the implicit first
 * attempt), an open state (games: sessions / on hold), or a container that is
 * not completed. Dropping freezes accumulated session progress into the
 * play's amount (exactly like completing does) and clears the open state.
 *
 * A title whose current attempt completed is changing its status, not
 * starting another attempt to give up on: the completion itself becomes the
 * drop, with its count unless one is given. A show watched to its end is
 * dropped as "not watching what comes next"; a season or an episode that is
 * watched has nothing left to skip.
 */
final readonly class DropAttempt
{
    public function __construct(
        private CaptureIssueReads $capture,
        private MediaTypeRegistry $types,
        private Hierarchy $hierarchy,
        private WatchCycleResolver $cycles,
        private Attempts $attempts,
        private MutationContext $mutations,
    ) {}

    /**
     * @param  int|null  $amount  hours already sunk into the attempt in the
     *                            type's progress unit; defaults to the open
     *                            state's accumulated sessions.
     */
    public function execute(User $user, MediaItem $item, WatchedAt $droppedAt, ?int $amount = null, ?int $playId = null): void
    {
        // The dropped-play write and the open-state cleanup are one unit: a
        // mid-sequence failure must never leave a dropped play sitting next to
        // a still-open state (they contradict). Snapshot read included so the
        // decision runs against a consistent view.
        DB::transaction(function () use ($user, $item, $amount, $droppedAt, $playId): void {
            $root = $this->hierarchy->rootOf($item);
            $cycleId = $this->cycles->activeFor($user, $root)?->id;
            $this->capture->execute($user, $root, $cycleId);
            $state = MediaUserState::query()
                ->where('user_id', $user->id)
                ->where('media_item_id', $item->id)
                ->first();

            $latest = $this->attempts->latest($user, $item, $cycleId);

            if ($state === null && $this->alreadyDropped($user, $item, $cycleId, $latest, $playId)) {
                return;
            }

            $completion = $this->attempts->completionForStatus($item, $state === null ? $latest : null, $playId);

            if ($completion !== null) {
                $this->dropCompletion($user, $item, $root, $completion, $droppedAt, $amount);

                return;
            }

            if (! $this->hasOpenAttempt($user, $item, $latest, $state, $cycleId)) {
                throw new NoOpenAttempt("Item [{$item->id}] has no open attempt to drop.");
            }

            $play = Play::query()->create([
                'user_id' => $user->id,
                'media_item_id' => $item->id,
                'watch_cycle_id' => $cycleId,
                'watched_at' => $droppedAt->of($item, $user),
                'outcome' => PlayOutcome::Dropped,
                'source' => $this->mutations->current()->value(),
                'amount' => $this->types->get($item->type)->progressUnit === null
                    ? null
                    : Attempts::counted($amount ?? $state?->progress),
            ]);

            $state?->delete();

            Event::dispatch(PlayRecorded::of($user->id, $this->mutations->current(), $item, $root, [$play]));
        });
    }

    /** A backdated drop still identifies a retry after another completion becomes the newest. */
    private function alreadyDropped(User $user, MediaItem $item, ?int $cycleId, ?Play $latest, ?int $playId): bool
    {
        if ($playId === null || $playId === $latest?->id) {
            return $latest?->outcome === PlayOutcome::Dropped;
        }

        return Play::query()
            ->historyOf($user, $item)
            ->inCycle($cycleId)
            ->whereKey($playId)
            ->where('outcome', PlayOutcome::Dropped->value)
            ->exists();
    }

    /** The completion that closed the attempt turns into its drop, in place: one entry, as the attempt had. */
    private function dropCompletion(User $user, MediaItem $item, MediaItem $root, Play $completion, WatchedAt $droppedAt, ?int $amount): void
    {
        $redated = Attempts::redated($completion, $droppedAt->of($item, $user), UserCalendar::of($user));
        if ($completion->watched_at?->toDateTimeString() !== $redated['watched_at']?->toDateTimeString()) {
            Attempts::rememberDate($completion);
        }

        $completion->update([
            'outcome' => PlayOutcome::Dropped,
            'source' => $this->mutations->current()->value(),
            ...$redated,
            'amount' => $this->types->get($item->type)->progressUnit === null ? null : $amount ?? $completion->amount,
        ]);

        Event::dispatch(PlayRecorded::of($user->id, $this->mutations->current(), $item, $root, [$completion]));
    }

    private function hasOpenAttempt(
        User $user,
        MediaItem $item,
        ?Play $latest,
        ?MediaUserState $state,
        ?int $cycleId,
    ): bool {
        // Sessions / on hold / manual in-progress = an open attempt, even
        // right after a completion (games: playthrough 2 in progress).
        if ($state !== null) {
            return true;
        }

        $definition = $this->types->get($item->type);

        if ($definition->playable) {
            return $this->attempts->canDrop($user, $item, $latest, $cycleId);
        }

        $leaves = $this->hierarchy->playableNodes($item, UserCalendar::of($user)->today());
        $aired = $leaves->filter(fn (SubtreeNode $leaf): bool => $leaf->aired);

        // A container that still grows is an open attempt even when caught
        // up — dropping it means "not watching what comes next", and so does
        // dropping a show watched to its end.
        if ($leaves->count() > $aired->count()) {
            return true;
        }

        if ($definition->isRoot()) {
            return true;
        }

        $parents = $aired->mapWithKeys(fn (SubtreeNode $leaf): array => [$leaf->id => $leaf->parentId])->all();

        return ! $this->attempts->settlement($user, $parents, $cycleId)->completes($parents);
    }
}
