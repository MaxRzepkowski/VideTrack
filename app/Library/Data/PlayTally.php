<?php

namespace App\Library\Data;

use App\Library\HistoryFactsQuery;
use App\Models\Play;
use App\Support\QueryRow;
use Closure;
use stdClass;

/** What one position's plays add up to — within one viewing cycle, or merged across them. */
final readonly class PlayTally
{
    public function __construct(
        /** Every entry: completions, skips and drops alike. */
        public int $entries,
        public int $completions,
        public ?string $lastWatchedAt = null,
        public ?string $lastDroppedAt = null,
        /** {@see Play::orderKeySql()} of the newest completion. */
        public ?string $lastWatchedKey = null,
        public ?string $lastDroppedKey = null,
        /** The newest drop's frozen counter. */
        public ?int $droppedAmount = null,
        /** Every entry's recorded cost, drops included: those hours were really played. */
        public ?int $totalAmount = null,
    ) {}

    /** One row of the per-cycle aggregate {@see HistoryFactsQuery} selects. */
    public static function fromRow(stdClass $row): self
    {
        return new self(
            entries: QueryRow::int($row, 'entry_count'),
            completions: QueryRow::int($row, 'play_count'),
            lastWatchedAt: QueryRow::textOrNull($row, 'last_watched_at'),
            lastDroppedAt: QueryRow::textOrNull($row, 'last_dropped_at'),
            lastWatchedKey: QueryRow::textOrNull($row, 'last_watched_key'),
            lastDroppedKey: QueryRow::textOrNull($row, 'last_dropped_key'),
            droppedAmount: QueryRow::intOrNull($row, 'dropped_amount'),
            totalAmount: QueryRow::intOrNull($row, 'total_amount'),
        );
    }

    /**
     * @param  non-empty-list<self>  $tallies
     */
    public static function merge(array $tallies): self
    {
        $amounts = array_filter(array_column($tallies, 'totalAmount'), fn (?int $amount): bool => $amount !== null);
        $lastWatched = self::newest($tallies, fn (self $tally): ?string => $tally->lastWatchedKey);
        $lastDrop = self::newest($tallies, fn (self $tally): ?string => $tally->lastDroppedKey);

        return new self(
            entries: array_sum(array_column($tallies, 'entries')),
            completions: array_sum(array_column($tallies, 'completions')),
            lastWatchedAt: $lastWatched?->lastWatchedAt,
            lastDroppedAt: $lastDrop?->lastDroppedAt,
            lastWatchedKey: $lastWatched?->lastWatchedKey,
            lastDroppedKey: $lastDrop?->lastDroppedKey,
            droppedAmount: $lastDrop?->droppedAmount,
            totalAmount: $amounts === [] ? null : array_sum($amounts),
        );
    }

    /**
     * Whether the newest entry is a drop — the attempt closed as dropped and
     * nothing reopened it since (a completing play either replaces the drop
     * in place or comes after it).
     */
    public function latestIsDrop(): bool
    {
        return $this->lastDroppedKey !== null
            && ($this->lastWatchedKey === null || $this->lastDroppedKey > $this->lastWatchedKey);
    }

    /**
     * The tally with the newest entry by that key; null when none has one.
     *
     * @param  non-empty-list<self>  $tallies
     * @param  Closure(self): (string|null)  $key
     */
    private static function newest(array $tallies, Closure $key): ?self
    {
        return array_reduce(
            $tallies,
            fn (?self $newest, self $tally): ?self => $key($tally) !== null && ($newest === null || $key($tally) > $key($newest)) ? $tally : $newest,
        );
    }
}
