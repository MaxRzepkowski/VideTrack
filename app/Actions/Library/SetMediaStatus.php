<?php

namespace App\Actions\Library;

use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeRegistry;
use App\Enums\MediaUserStatus;
use App\Enums\PlayOutcome;
use App\Library\Attempts;
use App\Library\Events\MediaStatusChanged;
use App\Library\Events\PlayRemoved;
use App\Library\MutationContext;
use App\Library\WatchCycleResolver;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LogicException;

/**
 * State of the OPEN attempt (on hold / manual in-progress): one row per
 * user + root. Closed attempts — completed or dropped — are play entries
 * handled by MarkWatched / DropAttempt instead.
 *
 * Clearing the status RESUMES the attempt, it does not throw it away: the
 * row also carries accumulated session progress, and someone who paused a
 * game after two hours paused the playing, not the two hours. Discarding
 * the whole attempt is {@see DiscardAttempt} — a separate, explicit request.
 *
 * A status changes the current attempt, wherever it stands: a dropped one is
 * resumed first, and a completed one is not completed any more — its
 * completion leaves the history and the attempt opens at its count. Another
 * attempt beside the completion is {@see StartOver}.
 */
final readonly class SetMediaStatus
{
    public function __construct(
        private MediaTypeRegistry $types,
        private Hierarchy $hierarchy,
        private WatchCycleResolver $cycles,
        private Attempts $attempts,
        private UndoDrop $undoDrop,
        private MutationContext $mutations,
    ) {}

    public function execute(User $user, MediaItem $item, ?MediaUserStatus $status): void
    {
        if ($status === null) {
            $state = MediaUserState::query()
                ->where('user_id', $user->id)
                ->where('media_item_id', $item->id)
                ->first();

            if ($state === null) {
                return;
            }

            $previous = $state->status;

            // Sessions survive the hold, and so does a counter set to zero —
            // an attempt started over from nothing; a row with no counter
            // carried nothing but the status and has no reason to stay.
            if ($state->progress !== null) {
                $state->status = MediaUserStatus::InProgress;
                $state->save();

                $this->announce($user, $item, MediaUserStatus::InProgress, $previous);

                return;
            }

            $state->delete();

            $this->announce($user, $item, null, $previous);

            return;
        }

        // The request refuses it already; a caller that skipped the request
        // must not write a state nothing reads.
        if (! $this->types->get($item->type)->takesOpenStatus()) {
            throw new LogicException("A [{$item->type}] holds no open attempt of its own.");
        }

        if ($status === MediaUserStatus::InProgress && ! $this->types->get($item->type)->takesProgressStatus()) {
            throw new LogicException("A [{$item->type}] is in progress through what is logged under it, not on its own.");
        }

        DB::transaction(function () use ($user, $item, $status): void {
            // Read before writing: the current attempt is either the dropped
            // one, resumed first with its counter, or the one a completion
            // closed. Undoing a drop uncovers what came before it, which is
            // history of its own, not the attempt being changed.
            $dropped = $this->attempts->closedByDrop($user, $item);

            $this->undoDrop->execute($user, $item);

            $previous = $this->currentStatus($user, $item);

            MediaUserState::query()->updateOrCreate(
                ['user_id' => $user->id, 'media_item_id' => $item->id],
                ['status' => $status, ...($dropped ? [] : $this->reopenCompletion($user, $item, $previous))],
            );

            $this->announce($user, $item, $status, $previous);
        });
    }

    /**
     * The completion that closed the current attempt leaves the history when
     * nothing is open on top of it, and the attempt opens at its count. A
     * container is completed by its episodes, which a status does not touch.
     *
     * @return array{progress?: int|null}
     */
    private function reopenCompletion(User $user, MediaItem $item, ?MediaUserStatus $open): array
    {
        $definition = $this->types->get($item->type);

        if ($open !== null || ! $definition->playable) {
            return [];
        }

        $root = $this->hierarchy->rootOf($item);
        $latest = $this->attempts->latest($user, $item, $this->cycles->activeFor($user, $root)?->id);

        if ($latest?->outcome !== PlayOutcome::Completed) {
            return [];
        }

        $latest->delete();

        Event::dispatch(new PlayRemoved(
            userId: $user->id,
            source: $this->mutations->current(),
            itemId: $item->id,
            rootId: $root->id,
            playIds: [$latest->id],
        ));

        return ['progress' => $definition->progressUnit === null ? null : $latest->amount ?? 0];
    }

    private function currentStatus(User $user, MediaItem $item): ?MediaUserStatus
    {
        $status = MediaUserState::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $item->id)
            ->value('status');

        return $status instanceof MediaUserStatus ? $status : null;
    }

    private function announce(
        User $user,
        MediaItem $item,
        ?MediaUserStatus $status,
        ?MediaUserStatus $previous,
    ): void {
        // Re-sending the status the attempt already carries changed nothing.
        if ($status === $previous) {
            return;
        }

        Event::dispatch(new MediaStatusChanged(
            userId: $user->id,
            source: $this->mutations->current(),
            itemId: $item->id,
            status: $status,
            previous: $previous,
        ));
    }
}
