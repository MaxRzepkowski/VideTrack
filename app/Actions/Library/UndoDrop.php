<?php

namespace App\Actions\Library;

use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeDefinition;
use App\Catalog\MediaTypeRegistry;
use App\Enums\MediaUserStatus;
use App\Enums\PlayOutcome;
use App\Library\Attempts;
use App\Library\Events\MediaStatusChanged;
use App\Library\Events\PlayRemoved;
use App\Library\LoggedSessions;
use App\Library\MutationContext;
use App\Library\WatchCycleResolver;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\UndoneDrop;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Un-drop ("resume"): the title was not given up after all, so the drop that
 * closed it leaves the history and the attempt it closed carries on. Anything
 * done to a dropped title but starting it over lands here first: a session,
 * a pause, an episode, a reader's position all continue that attempt.
 *
 * Only a title standing dropped with nothing open on top is resumed: an
 * attempt started over from the drop already carries on, and the drop under
 * it is history of its own. What the attempt opens with depends on its type:
 * - a counter (a game's hours, a book's page) reopens at what the drop froze,
 *   from zero when it froze nothing, so a game dropped after 30 hours
 *   resumes at 30 hours and a book at its page;
 * - a viewing without a counter (a film) has no attempt to hold open, so it
 *   returns to how it stood before it was given up: every drop that ends its
 *   history goes, or the title would still read dropped;
 * - a container (a show, a skipped season) loses the drop of its cycle and
 *   reads from its episodes again.
 *
 * Discarding asks for the attempt to go whole, counter included. Either way
 * the drop is remembered as taken back ({@see UndoneDrop}).
 */
final readonly class UndoDrop
{
    public function __construct(
        private MediaTypeRegistry $types,
        private Hierarchy $hierarchy,
        private WatchCycleResolver $cycles,
        private Attempts $attempts,
        private MutationContext $mutations,
    ) {}

    public function execute(User $user, MediaItem $item, LoggedSessions $sessions = LoggedSessions::Keep): void
    {
        DB::transaction(function () use ($user, $item, $sessions): void {
            if (! $this->attempts->closedByDrop($user, $item)) {
                return;
            }

            $root = $this->hierarchy->rootOf($item);
            $definition = $this->types->get($item->type);
            $drops = $this->dropsToUndo($user, $item, $this->cycles->activeFor($user, $root)?->id, $definition);
            $ids = array_values($drops->map(fn (Play $play): int => $play->id)->all());

            Play::query()->whereIn('id', $ids)->delete();
            $this->remember($user, $drops);

            Event::dispatch(new PlayRemoved(
                userId: $user->id,
                source: $this->mutations->current(),
                itemId: $item->id,
                rootId: $root->id,
                playIds: $ids,
            ));

            if ($sessions === LoggedSessions::Keep && $definition->progressUnit !== null && $definition->takesOpenStatus()) {
                $this->reopen($user, $item, $drops->first()->amount ?? 0);
            }
        });
    }

    /**
     * The drops that end the position's history in the cycle, newest first:
     * the latest one, or every one in a row for a viewing without a counter.
     *
     * @return Collection<int, Play>
     */
    private function dropsToUndo(User $user, MediaItem $item, ?int $cycleId, MediaTypeDefinition $definition): Collection
    {
        $trailing = Play::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $item->id)
            ->inCycle($cycleId)
            ->orderByDesc('watched_at')
            ->orderByDesc('id')
            ->get()
            ->takeWhile(fn (Play $play): bool => $play->outcome === PlayOutcome::Dropped);

        return $definition->playable && $definition->progressUnit === null ? $trailing : $trailing->take(1);
    }

    /**
     * Keeps the drops taken back, so a source that still tells them (a
     * service read whole every day, a file imported again) does not bring
     * them back.
     *
     * @param  Collection<int, Play>  $drops
     */
    private function remember(User $user, Collection $drops): void
    {
        UndoneDrop::query()->insert(array_values($drops->map(fn (Play $drop): array => [
            'user_id' => $user->id,
            'media_item_id' => $drop->media_item_id,
            'dropped_at' => $drop->watched_at,
            'undone_at' => now(),
        ])->all()));
    }

    /** The attempt open again at the counter its drop froze. */
    private function reopen(User $user, MediaItem $item, int $frozen): void
    {
        MediaUserState::query()->create([
            'user_id' => $user->id,
            'media_item_id' => $item->id,
            'status' => MediaUserStatus::InProgress,
            'progress' => $frozen,
        ]);

        Event::dispatch(new MediaStatusChanged(
            userId: $user->id,
            source: $this->mutations->current(),
            itemId: $item->id,
            status: MediaUserStatus::InProgress,
            previous: null,
        ));
    }
}
