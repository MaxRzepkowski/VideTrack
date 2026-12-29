<?php

namespace App\Actions\Library;

use App\Catalog\Hierarchy;
use App\Enums\PlayOutcome;
use App\Library\Attempts;
use App\Library\BackfillBatch;
use App\Library\BackfillOutcome;
use App\Library\BackfillRules;
use App\Library\Events\PlayAmountChanged;
use App\Library\Events\PlayRecorded;
use App\Library\IssueReadings;
use App\Library\MutationContext;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\UndoneDrop;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * An attempt the user's history elsewhere says was abandoned — added as a
 * dated fact, in the cycle under way on its date. A source read again tells
 * the same drop again, so it does not stand:
 * - when the position holds it already: the same moment, or the title still
 *   stands dropped (a date the source moves makes no second drop in a row);
 * - when the user took back a drop dated then or later here ({@see UndoneDrop}),
 *   or finished it in place, keeping its moment;
 * - when a completed viewing dated after it says the user went on since
 *   ({@see BackfillRules::completedAfter()}: for a show, only the viewings the
 *   library held before the batch).
 * A pause set before it closes with it, as dropping does; an attempt opened
 * after it stays open on top, the drop its history. A drop without a date
 * says neither, so it never closes an attempt open here; it stands on the
 * release date (or now) when the position holds no drop yet.
 */
final readonly class BackfillDrop
{
    public function __construct(
        private Hierarchy $hierarchy,
        private BackfillRules $rules,
        private Attempts $attempts,
        private IssueReadings $issues,
        private MutationContext $mutations,
    ) {}

    /**
     * @param  CarbonImmutable|null  $droppedAt  null when the source gives no date
     * @param  int|null  $amount  what the attempt had cost, in the type's progress unit
     */
    public function execute(User $user, MediaItem $item, ?CarbonImmutable $droppedAt, BackfillBatch $batch, ?int $amount = null): BackfillOutcome
    {
        return DB::transaction(function () use ($user, $item, $droppedAt, $batch, $amount): BackfillOutcome {
            if ($this->issues->hasIndividualHistory($user, $item)) {
                return BackfillOutcome::Differs;
            }

            $at = $droppedAt ?? WatchedAt::releaseDateOrNow()->of($item, $user);
            $root = $this->hierarchy->rootOf($item);
            $cycleId = $this->rules->cycleAt($user, $root, $at);
            $kept = $this->rules->amount($item, $amount);

            $drop = $droppedAt === null ? $this->anyDrop($user, $item) : $this->heldDrop($user, $item, $cycleId, $at);

            if ($drop !== null) {
                // The drop exists — but a missing frozen counter may still
                // fill in when a re-import brings it.
                if ($drop->amount === null && $kept !== null) {
                    $drop->update(['amount' => $kept]);
                    Event::dispatch(new PlayAmountChanged(userId: $user->id, source: $this->mutations->current(), itemId: $item->id, rootId: $root->id, playId: $drop->id, amount: $kept, previous: null));
                }

                return BackfillOutcome::Present;
            }

            $refused = $droppedAt === null
                ? $this->anyTakenBack($user, $item) || $this->attempts->isOpen($user, $item)
                : $this->takenBackSince($user, $item, $droppedAt) || $this->completedInPlace($user, $item, $cycleId, $droppedAt);

            if ($refused || $this->rules->completedAfter($user, $item, $cycleId, $at, $batch)) {
                return BackfillOutcome::Refused;
            }

            $play = Play::query()->create([
                'user_id' => $user->id,
                'media_item_id' => $item->id,
                'watch_cycle_id' => $cycleId,
                'watched_at' => $at,
                'outcome' => PlayOutcome::Dropped,
                'source' => $this->mutations->current()->value(),
                'amount' => $kept,
            ]);

            MediaUserState::query()
                ->where('user_id', $user->id)
                ->where('media_item_id', $item->id)
                ->where('updated_at', '<', $at)
                ->delete();

            $batch->added($play);
            Event::dispatch(PlayRecorded::of($user->id, $this->mutations->current(), $item, $root, [$play]));

            return BackfillOutcome::Written;
        });
    }

    /** The drop at that moment, or the one the title still stands dropped by. */
    private function heldDrop(User $user, MediaItem $item, ?int $cycleId, CarbonImmutable $at): ?Play
    {
        $same = Play::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $item->id)
            ->where('outcome', PlayOutcome::Dropped->value)
            ->whereIn('watched_at', BackfillRules::stampsOf($at))
            ->inCycle($cycleId)
            ->first();

        return $same ?? ($this->attempts->closedByDrop($user, $item) ? $this->attempts->current($user, $item) : null);
    }

    /** Whether the position was finished at that very moment: the drop completed in place, on its own date. */
    private function completedInPlace(User $user, MediaItem $item, ?int $cycleId, CarbonImmutable $at): bool
    {
        return Play::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $item->id)
            ->where('outcome', PlayOutcome::Completed->value)
            ->whereIn('watched_at', BackfillRules::stampsOf($at))
            ->inCycle($cycleId)
            ->exists();
    }

    /** Any drop of the position: one without a date cannot say which one it is. */
    private function anyDrop(User $user, MediaItem $item): ?Play
    {
        return Play::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $item->id)
            ->where('outcome', PlayOutcome::Dropped->value)
            ->latest('watched_at')
            ->first();
    }

    /** Whether the user took back any drop of the position: one without a date cannot say which. */
    private function anyTakenBack(User $user, MediaItem $item): bool
    {
        return UndoneDrop::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $item->id)
            ->exists();
    }

    /** Whether the user took back a drop of the position dated at that moment or later. */
    private function takenBackSince(User $user, MediaItem $item, CarbonImmutable $at): bool
    {
        return UndoneDrop::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $item->id)
            // Compared by wall clock, as the drop it was taken back from was found.
            ->where(function (Builder $since) use ($at): void {
                foreach (BackfillRules::stampsOf($at) as $stamp) {
                    $since->orWhere('dropped_at', '>=', $stamp);
                }
            })
            ->exists();
    }
}
