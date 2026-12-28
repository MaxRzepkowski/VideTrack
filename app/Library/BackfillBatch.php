<?php

namespace App\Library;

use App\Enums\PlayOutcome;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Support\Numbers;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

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

    /** @var array<string, true> any further inserts at this moment must wait in file order too */
    private array $waiting = [];

    private bool $matchingExact = true;

    private function __construct(private readonly int $lastPlayId) {}

    public static function begin(User $user): self
    {
        return new self(Numbers::int(Play::query()->where('user_id', $user->id)->max('id')) ?? 0);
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
        CarbonImmutable $at,
        PlayDatePrecision $precision,
        PlayOutcome $outcome,
        ?int $amount,
        ?MutationSource $source,
    ): Play|BackfillOutcome|null {
        $stamp = $at->toDateTimeString();
        $key = implode('|', [$item->id, $cycleId, $stamp, $precision->value, $outcome->value]);

        $this->remaining[$key] ??= $this->heldBefore(Play::query())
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

            // Local edits can arrive while a conflict waits for the file to finish.
            return $this->matchingExact ? $play : $play->fresh();
        }

        if ($this->matchingExact && ($this->remaining[$key] !== [] || isset($this->waiting[$stamp]))) {
            $this->waiting[$stamp] = true;

            return BackfillOutcome::Deferred;
        }

        return null;
    }

    /** All exact matches are spoken for. Pair the rest in export order. */
    public function finishExactMatches(): void
    {
        $this->matchingExact = false;
    }

    /**
     * @param  Builder<Play>  $plays
     * @return Builder<Play>
     */
    public function heldBefore(Builder $plays): Builder
    {
        return $plays->where('id', '<=', $this->lastPlayId);
    }
}
