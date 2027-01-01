<?php

namespace App\Actions\Library;

use App\Enums\PlayOutcome;
use App\Library\Data\IssueReadMapping;
use App\Library\Events\DropsUndone;
use App\Library\MutationContext;
use App\Models\EarlierPlayDate;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\UndoneDrop;
use App\Models\User;
use Carbon\CarbonInterface;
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
        $drops = [];
        $pending = [];
        foreach ($entries as $play) {
            if ($play->user_id === $user->id && $play->outcome === PlayOutcome::Dropped && ! $play->prior_attempt) {
                if ($play->media_item_id === $resumed?->id) {
                    array_push($pending, ...($play->pending_issue_refs ?? []));
                }
                $drops[$play->id] = $play;
            }
        }

        if ($drops === []) {
            return;
        }

        DB::transaction(function () use ($user, $drops, $resumed, $pending): void {
            // Deleting the drop detaches its known reads. Keep unresolved ones as well.
            if ($resumed !== null && $pending !== []) {
                $this->readings->execute($user, $resumed, new IssueReadMapping([], $pending));
            }

            foreach (array_chunk($this->corrections($drops), self::INSERT_BATCH) as $batch) {
                UndoneDrop::query()->insert($batch);
            }

            Event::dispatch(new DropsUndone($user->id, $this->mutations->current(), array_keys($drops)));
        });
    }

    /**
     * One row per date a drop stood under: a source read again tells it by
     * the date it had when the source was written.
     *
     * @param  array<int, Play>  $drops
     * @return list<array<string, mixed>>
     */
    private function corrections(array $drops): array
    {
        $now = now();
        $row = fn (Play $play, ?CarbonInterface $droppedAt): array => [
            'user_id' => $play->user_id,
            'media_item_id' => $play->media_item_id,
            'watch_cycle_id' => $play->watch_cycle_id,
            'dropped_at' => $droppedAt,
            'undone_at' => $now,
        ];

        $rows = [];
        foreach ($drops as $play) {
            $rows[] = $row($play, $play->watched_at);
        }

        foreach (EarlierPlayDate::query()->whereIntegerInRaw('play_id', array_keys($drops))->get() as $earlier) {
            $rows[] = $row($drops[$earlier->play_id], $earlier->watched_at);
        }

        return $rows;
    }
}
