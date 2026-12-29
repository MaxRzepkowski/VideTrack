<?php

namespace App\Actions\Library;

use App\Enums\PlayOutcome;
use App\Library\Data\IssueReadMapping;
use App\Library\Events\DropsUndone;
use App\Library\MutationContext;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\UndoneDrop;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** Preserve an explicit correction when a source repeats a drop that was removed or completed in place. */
final readonly class RememberUndoneDrops
{
    /** Five columns per correction, within SQLite's parameter limit. */
    private const INSERT_BATCH = 150;

    public function __construct(
        private MutationContext $mutations,
        private BackfillIssueReads $readings,
    ) {}

    /** @param iterable<Play> $entries */
    public function execute(User $user, iterable $entries, ?MediaItem $resumed = null): void
    {
        $rows = [];
        $pending = [];
        $now = now();
        foreach ($entries as $play) {
            if ($play->user_id === $user->id && $play->outcome === PlayOutcome::Dropped && ! $play->prior_attempt) {
                if ($play->media_item_id === $resumed?->id) {
                    array_push($pending, ...($play->pending_issue_refs ?? []));
                }
                $rows[$play->id] = [
                    'user_id' => $user->id,
                    'media_item_id' => $play->media_item_id,
                    'watch_cycle_id' => $play->watch_cycle_id,
                    'dropped_at' => $play->watched_at,
                    'undone_at' => $now,
                ];
            }
        }

        if ($rows === []) {
            return;
        }

        DB::transaction(function () use ($user, $rows, $resumed, $pending): void {
            // Deleting the drop detaches its known reads. Keep unresolved ones as well.
            if ($resumed !== null && $pending !== []) {
                $this->readings->execute($user, $resumed, new IssueReadMapping([], $pending));
            }

            foreach (array_chunk($rows, self::INSERT_BATCH) as $batch) {
                UndoneDrop::query()->insert($batch);
            }

            Event::dispatch(new DropsUndone($user->id, $this->mutations->current(), array_keys($rows)));
        });
    }
}
