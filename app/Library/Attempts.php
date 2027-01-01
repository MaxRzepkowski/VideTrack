<?php

namespace App\Library;

use App\Accounts\UserCalendar;
use App\Catalog\Data\SubtreeNode;
use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeRegistry;
use App\Enums\PlayOutcome;
use App\Exceptions\CompletionChanged;
use App\Models\EarlierPlayDate;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Support\Numbers;
use App\Support\QueryRow;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use stdClass;

/**
 * The attempt model's questions, asked by every way of writing the library:
 * which entry closed the latest attempt at a position in a cycle, and when a
 * container counts as fully watched.
 */
final readonly class Attempts
{
    public function __construct(
        private Hierarchy $hierarchy,
        private MediaTypeRegistry $types,
        private WatchCycleResolver $cycles,
    ) {}

    /** The newest entry of the position in the cycle; a tie of moments goes to the later write. */
    public function latest(User $user, MediaItem $item, ?int $cycleId): ?Play
    {
        return Play::query()->historyOf($user, $item)->inCycle($cycleId)->forCurrentAttempt()->first();
    }

    /** A reading without a date still closes the part in its original cycle. */
    public function canDrop(User $user, MediaItem $item, ?Play $latest, ?int $cycleId): bool
    {
        if ($latest !== null) {
            return $latest->outcome === PlayOutcome::Dropped;
        }

        return $cycleId !== null || ! $this->types->isIssue($item->type)
            || UndatedIssueReads::among($user, [$item->id]) === [];
    }

    /** Any interaction in a cycle counts, including a skip or a special. */
    public function hasHistory(User $user, MediaItem $root, ?int $cycleId): bool
    {
        $ids = $this->hierarchy->subtreeIds($root);

        return Play::query()->where('user_id', $user->id)->whereIn('media_item_id', $ids)->inCycle($cycleId)->exists()
            || ($cycleId === null && $this->types->hasIssues($root->type) && UndatedIssueReads::among($user, $ids) !== []);
    }

    /**
     * Dropping or reopening a completion rewrites history. The caller must
     * have seen that very entry, even if a newer one has the same date.
     * An open attempt has no closing entry.
     */
    public function completionForStatus(MediaItem $item, ?Play $closingEntry, ?int $playId): ?Play
    {
        $type = $this->types->get($item->type);
        $completion = $type->playable && $type->takesOpenStatus() && $closingEntry?->outcome === PlayOutcome::Completed
            ? $closingEntry
            : null;

        if ($completion?->id !== $playId) {
            throw new CompletionChanged('The requested completion does not match the current attempt.');
        }

        return $completion;
    }

    /** The newest entry of the position in the cycle under way for it: what closed its latest attempt. */
    public function current(User $user, MediaItem $item): ?Play
    {
        return $this->latest($user, $item, $this->cycles->activeFor($user, $this->hierarchy->rootOf($item))?->id);
    }

    /**
     * Whether the title stands dropped with nothing reopened on top: its newest
     * entry in the active cycle is a drop and no attempt is open beside it.
     * Anything done to such a title but starting it over carries on the
     * dropped attempt (the resume action, `UndoDrop`).
     */
    public function closedByDrop(User $user, MediaItem $item): bool
    {
        if ($this->isOpen($user, $item)) {
            return false;
        }

        return $this->current($user, $item)?->outcome === PlayOutcome::Dropped;
    }

    /**
     * Whether the title stands finished with nothing open on top: its newest
     * entry in the active cycle is a completion and no attempt is open.
     * Reaching the end of such a title again reports no new reading.
     */
    public function closedByCompletion(User $user, MediaItem $item): bool
    {
        if ($this->isOpen($user, $item)) {
            return false;
        }

        return $this->current($user, $item)?->outcome === PlayOutcome::Completed;
    }

    /**
     * Whether a new attempt was started over from the drop that is the latest
     * entry: an attempt is open on top of it. The drop is then history of its
     * own, and what closes the new attempt stands beside it.
     */
    public function startedOverFrom(User $user, MediaItem $item, ?Play $latest): bool
    {
        return $latest?->outcome === PlayOutcome::Dropped && $this->isOpen($user, $item);
    }

    /** A counter that never moved records no cost, not a cost of zero. */
    public static function counted(?int $progress): ?int
    {
        return $progress === 0 ? null : $progress;
    }

    /**
     * The date of an entry rewritten in place. Handed back the moment shown
     * for a day without an hour, the entry keeps that day; anything else is a
     * moment of its own, or no date at all.
     *
     * @return array{watched_at: CarbonInterface|null, date_precision: PlayDatePrecision}
     */
    public static function redated(Play $play, ?CarbonImmutable $at, UserCalendar $calendar): array
    {
        $kept = $at !== null && $play->date_precision->shown($play->watched_at, $calendar)?->equalTo($at) === true;

        return $kept && $play->date_precision === PlayDatePrecision::Day
            ? ['watched_at' => $play->watched_at, 'date_precision' => PlayDatePrecision::Day]
            : ['watched_at' => $at, 'date_precision' => PlayDatePrecision::Exact];
    }

    /** Keeps the date an entry stands under before it gets another: a source read again still tells it by that one. */
    public static function rememberDate(Play $play): void
    {
        EarlierPlayDate::query()->firstOrCreate(['play_id' => $play->id, 'watched_at' => $play->watched_at]);
    }

    /** Whether an attempt at the position is open: in progress or on hold. */
    public function isOpen(User $user, MediaItem $item): bool
    {
        return MediaUserState::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $item->id)
            ->exists();
    }

    /**
     * What one cycle settled of these leaves, read from the history: their own
     * entries, and their seasons' drops.
     *
     * @param  array<int, int|null>  $parents  leaf id => its parent's id ({@see parents()})
     */
    public function settlement(User $user, array $parents, ?int $cycleId, ?MediaItem $root = null): Settlement
    {
        $completions = Play::query()
            ->where('user_id', $user->id)
            ->whereIn('media_item_id', array_keys($parents))
            ->inCycle($cycleId)
            ->toBase()
            ->groupBy('media_item_id')
            ->selectRaw('media_item_id, SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) AS completions', [PlayOutcome::Completed->value])
            ->get()
            ->mapWithKeys(fn (stdClass $row): array => [QueryRow::int($row, 'media_item_id') => QueryRow::int($row, 'completions')]);

        $drops = Numbers::ints(Play::query()
            ->where('user_id', $user->id)
            ->where('outcome', PlayOutcome::Dropped->value)
            ->whereIn('media_item_id', array_values(array_unique(array_filter($parents))))
            ->inCycle($cycleId)
            ->distinct()
            ->pluck('media_item_id'));

        $undated = $cycleId === null && $root !== null && $this->types->hasIssues($root->type)
            ? UndatedIssueReads::among($user, array_keys($parents)) : [];

        return new Settlement($completions->all() + array_fill_keys($undated, 1), array_fill_keys($drops, true));
    }

    /**
     * @param  Collection<int, MediaItem>  $leaves
     * @return array<int, int|null> leaf id => its parent's id
     */
    public static function parents(Collection $leaves): array
    {
        return $leaves->mapWithKeys(fn (MediaItem $leaf): array => [$leaf->id => $leaf->parent_id])->all();
    }

    /**
     * Every aired playable descendant has a completed play — the threshold at
     * which an intermediate container's drop stops holding.
     */
    public function fullyWatched(User $user, MediaItem $container, ?int $cycleId): bool
    {
        $aired = $this->hierarchy->playableNodes($container, UserCalendar::of($user)->today())
            ->filter(fn (SubtreeNode $leaf): bool => $leaf->aired)
            ->pluck('id');

        if ($aired->isEmpty()) {
            return false;
        }

        $completed = Play::query()
            ->where('user_id', $user->id)
            ->where('outcome', PlayOutcome::Completed->value)
            ->whereIn('media_item_id', $aired)
            ->inCycle($cycleId)
            ->distinct()
            ->count('media_item_id');

        return $completed === $aired->count();
    }
}
