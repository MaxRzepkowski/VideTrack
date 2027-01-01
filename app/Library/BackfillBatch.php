<?php

namespace App\Library;

use App\Enums\PlayOutcome;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\TaskRun;
use App\Models\User;
use App\Support\Numbers;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The entries one source brings at once — one import, one restored backup.
 * They tell the source's picture together: a file listing a show's episodes
 * and that the show is dropped says what the show is now, so the episodes it
 * brings do not refuse that drop. What the library held before the batch
 * began is history the source's status is weighed against.
 */
final class BackfillBatch
{
    /** @var array<string, array<int, Play>> unpaired local attempts in export order */
    private array $remaining = [];

    /** @var array<string, true> moment => any further inserts at it must wait in file order too */
    private array $waiting = [];

    /** @var array<string, int> tie key => how many of the file's entries wait for the exact matches */
    private array $deferred = [];

    /** @var list<int> entries spoken for by a row of the file, which no other row tells by an earlier date */
    private array $spokenFor = [];

    /** @var array<int, list<int>> item id => the entries this batch already told of */
    private array $told = [];

    private bool $matchingExact = true;

    private int $undatedReads = 0;

    public function addedUndatedReads(int $count): void
    {
        $this->undatedReads += $count;
    }

    public function undatedReadsRestored(): int
    {
        return $this->undatedReads;
    }

    private function __construct(
        private readonly int $attemptStart,
        private readonly int $batchStart,
        private readonly ?int $taskId,
    ) {}

    public static function begin(User $user, ?TaskRun $task = null): self
    {
        $last = Numbers::int(Play::query()->where('user_id', $user->id)->max('id')) ?? 0;
        if ($task !== null && $task->import_start_play_id === null) {
            $task->update(['import_start_play_id' => $last]);
        }

        return new self($last, $task->import_start_play_id ?? $last, $task?->id);
    }

    /** Called inside the transaction that creates the play. */
    public function added(Play $play): void
    {
        $this->met($play);

        if ($this->taskId !== null) {
            DB::table('import_plays')->insert(['task_run_id' => $this->taskId, 'play_id' => $play->id]);
        }
    }

    /** An entry the library held already, told again by this batch. */
    public function met(Play $play): void
    {
        $this->told[$play->media_item_id][] = $play->id;
    }

    /**
     * The entries on the item this batch told of so far: another viewing in
     * the same file is none of them.
     *
     * @return list<int>
     */
    public function toldOf(MediaItem $item): array
    {
        return $this->told[$item->id] ?? [];
    }

    /** Attempts in this group are paired in file order after exact matches. */
    public static function tieKey(
        MediaItem $item,
        ?int $cycleId,
        ?CarbonImmutable $at,
        PlayDatePrecision $precision,
        PlayOutcome $outcome,
    ): string {
        return implode('|', [$item->id, $cycleId, $at?->toDateTimeString(), $precision->value, $outcome->value]);
    }

    /**
     * A backup may list even identical attempts more than once. Reserve
     * exact matches first: if the backup says 30 and 90 minutes and only
     * the 90 remains here, it belongs to the second entry.
     */
    public function matchPlay(
        User $user,
        MediaItem $item,
        ?int $cycleId,
        ?CarbonImmutable $at,
        PlayDatePrecision $precision,
        PlayOutcome $outcome,
        ?int $amount,
        ?MutationSource $source,
    ): Play|BackfillOutcome|null {
        $stamp = $at?->toDateTimeString() ?? 'undated';
        $key = self::tieKey($item, $cycleId, $at, $precision, $outcome);

        // A retry must pair attempts it wrote on an earlier pass through the file.
        $this->remaining[$key] ??= Play::query()
            ->where('id', '<=', $this->attemptStart)
            ->where('user_id', $user->id)
            ->where('media_item_id', $item->id)
            ->inCycle($cycleId)
            ->where('watched_at', $at)
            ->where('date_precision', $precision->value)
            ->where('outcome', $outcome->value)
            ->orderBy('id')
            ->get()
            ->all();

        foreach ($this->remaining[$key] as $index => $play) {
            if ($this->matchingExact && ($play->amount !== $amount || ($source !== null && $play->source !== $source->value()))) {
                continue;
            }

            unset($this->remaining[$key][$index]);
            $this->spokenFor[] = $play->id;

            // Local edits can arrive while a conflict waits for the file to finish.
            return $this->matchingExact ? $play : $play->fresh();
        }

        $redated = $this->redatedSince($user, $item, $cycleId, $at, $outcome);

        if ($this->matchingExact && ($this->remaining[$key] !== [] || $redated !== null || isset($this->waiting[$stamp]))) {
            $this->waiting[$stamp] = true;
            $this->deferred[$key] = ($this->deferred[$key] ?? 0) + 1;

            return BackfillOutcome::Deferred;
        }

        if ($redated !== null) {
            $this->spokenFor[] = $redated->id;
        }

        return $redated;
    }

    /**
     * The entry that stood at this moment when the backup was taken, and was
     * given another date since. It waits for every row at an entry's present
     * date: the backup may tell it by that one as well, and the row at the
     * earlier date is then another attempt.
     */
    private function redatedSince(User $user, MediaItem $item, ?int $cycleId, ?CarbonImmutable $at, PlayOutcome $outcome): ?Play
    {
        return Play::query()
            ->where('id', '<=', $this->attemptStart)
            ->where('user_id', $user->id)
            ->where('media_item_id', $item->id)
            ->inCycle($cycleId)
            ->where('outcome', $outcome->value)
            ->whereKeyNot($this->spokenFor)
            ->onceDated([$at])
            ->orderBy('id')
            ->first();
    }

    /** All exact matches are spoken for. Pair the rest in export order, each row at an entry's present date before any at an earlier one. */
    public function finishExactMatches(): void
    {
        foreach ($this->deferred as $key => $rows) {
            foreach (array_slice($this->remaining[$key], 0, $rows) as $play) {
                $this->spokenFor[] = $play->id;
            }
        }

        $this->matchingExact = false;
    }

    /**
     * @param  Builder<Play>  $plays
     * @return Builder<Play>
     */
    public function heldBefore(Builder $plays): Builder
    {
        if ($this->taskId === null) {
            return $plays->where('id', '<=', $this->batchStart);
        }

        // Entries made by the user or a different task during a wait still count.
        return $plays->where(fn (Builder $query) => $query
            ->where('id', '<=', $this->batchStart)
            ->orWhereNotExists(DB::table('import_plays')
                ->whereColumn('play_id', 'plays.id')
                ->where('task_run_id', $this->taskId)));
    }
}
