<?php

namespace App\Library;

use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\MediaDetails;
use App\Catalog\Data\MediaSummary;
use App\Catalog\MediaItemSummaries;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\StoredPositions;
use App\Library\Data\EpisodePointer;
use App\Library\Data\HistoryState;
use App\Library\Data\PlayingEntry;
use App\Library\Data\ReadingProgress;
use App\Library\Data\UserMediaState;
use App\Models\LibraryEntry;
use App\Models\MediaItem;
use App\Models\User;
use App\Models\WatchCycle;
use App\Support\QueryRow;
use Illuminate\Support\Collection;

/**
 * The `userStates` page prop: one state per summary, keyed "type:ref", read
 * from the projection the writes keep. A position nobody persisted is
 * untouched. A persisted container the user has no history on has no entry,
 * but still counts its aired episodes and knows its first one; that rare
 * case is worked out live, by the same calculator the projection uses.
 */
final readonly class LibraryStates
{
    public function __construct(
        private MediaTypeRegistry $types,
        private LibraryStateCalculator $calculator,
        private PositionMarksQuery $marks,
        private StoredPositions $stored,
    ) {}

    /**
     * Every card of a details page, extras included: those cards get live
     * actions too.
     *
     * @return array<string, UserMediaState>
     */
    public function resolveForDetails(User $user, MediaDetails $details): array
    {
        return $this->resolve($user, $details->cards());
    }

    /**
     * One persisted item's state — for an action that has to act on what the
     * user was shown, rather than re-deriving it by a rule of its own.
     */
    public function resolveItem(User $user, MediaItem $item): UserMediaState
    {
        $summary = MediaItemSummaries::summary($item);

        return $this->resolve($user, [$summary])[$summary->key()];
    }

    /**
     * @param  list<MediaSummary>  $summaries
     * @param  list<IssueEntry>  $index
     * @return array<string, UserMediaState>
     */
    public function forIssues(User $user, MediaSummary $comic, array $summaries, array $index, ?PlayingEntry $reading = null): array
    {
        if ($reading?->preview() !== null) {
            return $this->forDashboard($user, [$reading], $summaries);
        }
        if ($reading?->nextPart !== null) {
            $summaries[] = $reading->nextPart;
        }

        return $this->read($user, $summaries, $comic, $index);
    }

    /** @param iterable<MediaSummary> $summaries
     * @return array<string, UserMediaState>
     */
    public function resolve(User $user, iterable $summaries): array
    {
        return $this->read($user, $summaries);
    }

    /**
     * @param  list<PlayingEntry>  $playing
     * @param  list<MediaSummary>  $cards
     * @return array<string, UserMediaState>
     */
    public function forDashboard(User $user, array $playing, array $cards): array
    {
        $readings = [];
        foreach ($playing as $entry) {
            $cards[] = $entry->media;
            if ($entry->nextPart !== null) {
                $cards[] = $entry->nextPart;
            }
            if (($preview = $entry->preview()) !== null) {
                $readings[$entry->media->key()] = $preview;
            }
        }

        return $this->read($user, $cards, readings: $readings);
    }

    /**
     * @param  iterable<MediaSummary>  $summaries
     * @param  list<IssueEntry>  $index
     * @param  array<string, ReadingProgress>  $readings
     * @return array<string, UserMediaState>
     */
    private function read(User $user, iterable $summaries, ?MediaSummary $comic = null, array $index = [], array $readings = []): array
    {
        $keys = [];

        foreach ($summaries as $summary) {
            $keys[$summary->key()] = [$summary->type, $summary->ref];
        }

        if ($keys === []) {
            return [];
        }

        // A position of a switched-off type is not found: its card reads untouched until the module returns.
        $items = $this->stored->among($keys);
        $history = $this->history($user, collect($items)->keyBy(fn (MediaItem $item): int => $item->id));
        $marks = $this->marks->of($user, collect($items)->values());

        $states = [];
        $preview = [];
        if ($comic !== null && $index !== []) {
            $series = $items[$comic->key()] ?? null;
            $preview = $this->calculator->preview($user, $comic, $index, $history[$series->id ?? 0] ?? HistoryState::untouched(), $series);
        }

        foreach ($keys as $key => [$type]) {
            $item = $items[$key] ?? null;
            $reading = $preview[$key] ?? $history[$item->id ?? 0] ?? null;
            if ($reading !== null && isset($readings[$key])) {
                $reading = $reading->withReading($readings[$key]);
            }
            $states[$key] = $reading === null
                ? UserMediaState::untouched()
                : $marks->stateOf($item->id ?? 0, $reading, $reading->startsOver($this->types->get($type)));
        }

        return $states;
    }

    /**
     * @param  Collection<int, MediaItem>  $items
     * @return array<int, HistoryState> by item id
     */
    private function history(User $user, Collection $items): array
    {
        $entries = LibraryEntry::query()
            // A cancellation can free the same cycle number for a new run.
            // The unique user, root and number lookup also covers each child.
            ->addSelect(['cycle_id' => WatchCycle::query()->select('id')
                ->whereColumn('watch_cycles.user_id', 'library_entries.user_id')
                ->whereColumn('watch_cycles.media_item_id', 'library_entries.root_id')
                ->whereColumn('watch_cycles.number', 'library_entries.cycle')])
            ->where('user_id', $user->id)
            ->whereIn('media_item_id', $items->keys())
            ->get()
            ->keyBy(fn (LibraryEntry $entry): int => $entry->media_item_id);

        $pointers = $this->pointers($entries);
        $history = [];

        foreach ($entries as $itemId => $entry) {
            $history[$itemId] = HistoryState::fromEntry($entry, $pointers[$itemId] ?? null, QueryRow::intOrNull($entry, 'cycle_id'));
        }

        $live = $items
            ->reject(fn (MediaItem $item): bool => $entries->has($item->id) || $this->types->get($item->type)->playable);

        $history += $live->isEmpty() ? [] : $this->calculator->compute($user, $live);

        foreach ($items as $itemId => $item) {
            $history[$itemId] ??= HistoryState::untouched();
        }

        return $history;
    }

    /**
     * @param  Collection<int, LibraryEntry>  $entries
     * @return array<int, EpisodePointer> item id => the episode it is up to
     */
    private function pointers(Collection $entries): array
    {
        $nextIds = $entries->pluck('next_episode_id')->filter()->unique();

        if ($nextIds->isEmpty()) {
            return [];
        }

        $episodes = MediaItem::query()
            ->whereIn('id', $nextIds)
            ->with('parent:id,number')
            ->get(['id', 'parent_id', 'type', 'provider_ref', 'title', 'number', 'metadata'])
            ->keyBy('id');

        $pointers = [];

        foreach ($entries as $itemId => $entry) {
            $episode = $entry->next_episode_id === null ? null : $episodes->get($entry->next_episode_id);

            if ($episode !== null) {
                $pointers[$itemId] = EpisodePointer::at($episode, $itemId);
            }
        }

        return $pointers;
    }
}
