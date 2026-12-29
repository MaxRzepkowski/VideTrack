<?php

namespace App\Actions\Library;

use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProgressTotals;
use App\Enums\MediaUserStatus;
use App\Enums\PlayOutcome;
use App\Exceptions\AttemptAlreadyOpen;
use App\Exceptions\CannotStartOver;
use App\Exceptions\NothingToStartOver;
use App\Library\Attempts;
use App\Library\AttemptStatus;
use App\Library\Data\HistoryState;
use App\Library\Events\MediaStatusChanged;
use App\Library\Events\PlayRecorded;
use App\Library\LibraryStates;
use App\Library\MutationContext;
use App\Library\WatchCycleResolver;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LogicException;

/**
 * A new attempt beside the history: everything recorded so far stays as it
 * is — a drop, a completion, the statistics — and the new attempt stands next
 * to it. This is the one way a drop is kept and the one way a completion is
 * repeated as a separate playthrough; anything else done to a title changes
 * its current attempt ({@see SetMediaStatus}, {@see UndoDrop}).
 *
 * - A show starts a new viewing cycle, its status read from the episodes of
 *   that cycle; a season starts its show over. Which titles can start over
 *   is the state's to say ({@see HistoryState::startsOver()}).
 * - A title of its own takes the new attempt's status: an open one (being
 *   played from zero, or paused) or a closed one, an entry dated when it was
 *   finished or given up on. The current open attempt is left alone, so an
 *   open one waits until it is closed.
 *
 * Asking for the open attempt that is already open, or for a new cycle not
 * yet watched, changes nothing.
 */
final readonly class StartOver
{
    public function __construct(
        private MediaTypeRegistry $types,
        private Hierarchy $hierarchy,
        private WatchCycleResolver $cycles,
        private ProgressTotals $totals,
        private LibraryStates $states,
        private StartRewatch $rewatch,
        private MutationContext $mutations,
    ) {}

    /**
     * @param  AttemptStatus|null  $status  a title of its own only; null opens it in progress
     *                                      where it counts its progress, and watches it otherwise
     * @param  int|null  $amount  a closed attempt's count in the type's progress unit
     */
    public function execute(User $user, MediaItem $item, ?AttemptStatus $status, WatchedAt $at, ?int $amount = null): void
    {
        $definition = $this->types->get($item->type);

        // The request refuses both already; a caller that skipped it must not
        // write an attempt nothing reads.
        if (! $definition->startsOver()) {
            throw new LogicException("A [{$item->type}] holds no attempt to start over.");
        }

        if ($status !== null && ! $definition->playable) {
            throw new LogicException('A container starts a cycle, which takes no status.');
        }

        if ($status === AttemptStatus::InProgress && ! $definition->takesProgressStatus()) {
            throw new LogicException("A [{$item->type}] is not in progress on its own.");
        }

        try {
            DB::transaction(function () use ($user, $item, $status, $at, $amount, $definition): void {
                if (! $definition->playable) {
                    $this->startCycle($user, $this->hierarchy->rootOf($item));

                    return;
                }

                $this->addAttempt($user, $item, $status ?? ($definition->progressUnit === null ? AttemptStatus::Completed : AttemptStatus::InProgress), $at, $amount);
            });
        } catch (UniqueConstraintViolationException) {
            // Two requests raced to open the same attempt; the other one won.
            throw new AttemptAlreadyOpen("Item [{$item->id}] was started over by a concurrent request.");
        }
    }

    private function addAttempt(User $user, MediaItem $title, AttemptStatus $status, WatchedAt $at, ?int $amount): void
    {
        if (! $this->states->resolveItem($user, $title)->canStartOver) {
            throw new CannotStartOver("Item [{$title->id}] has no history to start over beside.");
        }

        $outcome = $status->outcome();

        if ($outcome !== null) {
            $this->close($user, $title, $outcome, $at, $amount);

            return;
        }

        $open = $status->open() ?? throw new LogicException('An attempt is either open or closed.');

        $this->open($user, $title, $open);
    }

    /** The new attempt, already closed: an entry of its own, dated when it was finished or given up on. */
    private function close(User $user, MediaItem $title, PlayOutcome $outcome, WatchedAt $at, ?int $amount): void
    {
        $counts = $this->types->get($title->type)->progressUnit !== null;

        $play = Play::query()->create([
            'user_id' => $user->id,
            'media_item_id' => $title->id,
            'watch_cycle_id' => $this->cycles->activeFor($user, $title)?->id,
            'watched_at' => $at->of($title, $user),
            'outcome' => $outcome,
            'source' => $this->mutations->current()->value(),
            'amount' => match (true) {
                ! $counts => null,
                // A title read to its end counts its whole length, as finishing it does.
                $outcome === PlayOutcome::Completed => $amount ?? $this->totals->of($title),
                default => Attempts::counted($amount),
            },
        ]);

        Event::dispatch(PlayRecorded::of($user->id, $this->mutations->current(), $title, $title, [$play]));
    }

    /** The new attempt, open from nothing. */
    private function open(User $user, MediaItem $title, MediaUserStatus $status): void
    {
        $current = MediaUserState::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $title->id)
            ->first();

        if ($current?->status === $status) {
            return;
        }

        if ($current !== null) {
            throw new AttemptAlreadyOpen("Item [{$title->id}] already has an open attempt.");
        }

        MediaUserState::query()->create([
            'user_id' => $user->id,
            'media_item_id' => $title->id,
            'status' => $status,
            'progress' => $this->types->get($title->type)->progressUnit === null ? null : 0,
        ]);

        Event::dispatch(new MediaStatusChanged(
            userId: $user->id,
            source: $this->mutations->current(),
            itemId: $title->id,
            status: $status,
            previous: null,
        ));
    }

    private function startCycle(User $user, MediaItem $show): void
    {
        $cycle = $this->cycles->activeFor($user, $show);
        $begun = Play::query()
            ->where('user_id', $user->id)
            ->whereIn('media_item_id', $this->hierarchy->subtreeIds($show))
            ->inCycle($cycle?->id)
            ->exists();

        // A new cycle nobody watched yet is the start over asked for.
        if ($cycle !== null && $cycle->number > 1 && ! $begun) {
            return;
        }

        if (! $this->states->resolveItem($user, $show)->canStartOver) {
            throw new NothingToStartOver("Item [{$show->id}] is neither watched to its end nor dropped after an episode.");
        }

        $this->rewatch->execute($user, $show);
    }
}
