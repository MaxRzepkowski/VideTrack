<?php

namespace App\Library;

use App\Catalog\Data\CascadeLeaf;
use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\IssuePublication;
use App\Catalog\IssueCardCache;
use App\Catalog\ItemMetadata;
use App\Library\Data\EpisodePointer;
use App\Library\Data\HistoryState;
use App\Library\Data\ReadingProgress;
use App\Models\MediaItem;
use App\Models\User;
use App\Support\QueryRow;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\JoinClause;
use stdClass;

/** Preview changed release dates using the same issue identities as the next-read action. */
final readonly class IssuePreview
{
    public function __construct(private IssueCardCache $cache, private HistoryFactsQuery $history) {}

    /** @return array<int, bool> Availability overrides by issue id across all cycles. */
    public function availability(MediaItem $series, CarbonInterface $today): array
    {
        $known = $this->dated($this->cache->known($series->provider, $series->provider_ref));
        if ($known === []) {
            return [];
        }

        $rows = $series->listedChildren()->whereIn('provider_ref', array_keys($known))
            ->select('id', 'provider_ref')->selectRaw(ItemMetadata::ISSUE_SALE.' as sale_date')->toBase()->get();
        $availability = [];
        foreach ($rows as $row) {
            $available = $this->released($row, $known, $today);
            if ($available !== null) {
                $availability[QueryRow::int($row, 'id')] = $available;
            }
        }

        return $availability;
    }

    /**
     * @param  list<IssueEntry>  $index
     */
    public function projected(User $user, MediaItem $series, array $index, HistoryState $state, CarbonInterface $today): ?ReadingProgress
    {
        if ($state->segments === null) {
            return null;
        }

        $known = [];
        foreach ($index as $entry) {
            $known[$series->provider_ref.':'.$entry->id] = IssuePublication::of($entry);
        }

        return $this->many($user, [$series->id => $series], [$series->id => $known], $today)[$series->id] ?? null;
    }

    /**
     * @param  array<int, MediaItem>  $series
     * @param  array<int, array<string, IssuePublication>>  $known
     * @return array<int, ReadingProgress>
     */
    public function many(User $user, array $series, array $known, CarbonInterface $today): array
    {
        $dated = array_filter(array_map($this->dated(...), array_intersect_key($known, $series)));
        if ($dated === []) {
            return [];
        }

        // A newly released issue had no slot in the progress bar. Its own
        // projected row still records any reading or skip in this cycle.
        $parts = MediaItem::query()->whereIntegerInRaw('parent_id', array_keys($dated))->whereNull('gone_at')
            ->leftJoin('library_entries as history', fn (JoinClause $join) => $join
                ->on('history.media_item_id', 'media_items.id')->where('history.user_id', $user->id))
            ->select('media_items.id', 'parent_id', 'type', 'provider_ref', 'title', 'number', 'runtime', 'history.watched', 'history.latest_dropped', 'history.cycle')
            ->selectRaw(ItemMetadata::ISSUE_NUMBER.' as issue_number, '.ItemMetadata::ISSUE_SALE.' as sale_date')
            ->withAiredFlag($today)->orderBy('number')->toBase()->get()->groupBy('parent_id');
        $results = $repeated = [];
        foreach ($parts as $id => $rows) {
            $preview = $this->visible($rows, $dated[$id], $today);
            if ($preview !== null) {
                [$reading, $parents] = $preview;
                $results[(int) $id] = $reading;
                if ($parents !== null) {
                    $repeated[(int) $id] = $parents;
                }
            }
        }

        // The current projection alone accounts for first readings. Only
        // rereads with a changed set of available issues need older cycles.
        foreach ($this->history->completedIssueCycles($user, $repeated) as $id => $completed) {
            $results[$id] = $results[$id]->withCompletedCycles($completed);
        }

        return $results;
    }

    /**
     * @param  array<string, IssuePublication>  $known
     * @return array<string, IssuePublication>
     */
    private function dated(array $known): array
    {
        return array_filter($known, fn (IssuePublication $card): bool => $card->releaseDate() !== null);
    }

    /** @param  array<string, IssuePublication>  $known */
    private function released(stdClass $row, array $known, CarbonInterface $today): ?bool
    {
        $card = $known[QueryRow::text($row, 'provider_ref')] ?? null;
        if ($card === null || ($card->saleDate === null && QueryRow::textOrNull($row, 'sale_date') !== null)) {
            return null;
        }

        return MediaItem::airedBy($card->releaseDate(), null, $today);
    }

    /**
     * @param  iterable<stdClass>  $rows
     * @param  array<string, IssuePublication>  $known
     * @return array{ReadingProgress, array<int, int|null>|null}|null
     */
    private function visible(iterable $rows, array $known, CarbonInterface $today): ?array
    {
        $changed = $repeated = false;
        $visible = $completed = [];
        foreach ($rows as $row) {
            $repeated = $repeated || QueryRow::intOrNull($row, 'cycle') > 1;
            $stored = QueryRow::int($row, 'aired') === 1;
            $available = $this->released($row, $known, $today) ?? $stored;
            $changed = $changed || $available !== $stored;
            if (! $available) {
                continue;
            }

            $leaf = CascadeLeaf::fromRow($row, true, [QueryRow::int($row, 'number')]);
            $visible[] = $leaf;
            $watched = QueryRow::intOrNull($row, 'watched') === 1;
            if ($watched || QueryRow::intOrNull($row, 'latest_dropped') === 1) {
                $completed[$leaf->id] = (int) $watched;
            }
        }
        if (! $changed) {
            return null;
        }

        $gap = (new Settlement($completed, []))->firstGap($visible);
        $read = array_sum($completed);

        $reading = new ReadingProgress(
            read: $read,
            available: count($visible),
            next: $gap === null ? null : EpisodePointer::to($gap['leaf']),
            skipped: count($completed) - $read,
            position: $gap['position'] ?? null,
            nextId: $gap['leaf']->id ?? null,
        );

        return [$reading, $repeated ? array_column($visible, 'parentId', 'id') : null];
    }
}
