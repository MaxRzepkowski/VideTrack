<?php

namespace App\Catalog;

use App\Catalog\Contracts\SupportsIssues;
use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\IssuePublication;
use App\Catalog\Data\MediaSummary;
use App\Events\Media\IssueOrderChanging;
use App\Events\Media\TitleRefreshed;
use App\Models\MediaItem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** Store the complete reading order. Only requested and newly discovered issues need publication details. */
final readonly class IssueCatalog
{
    /** Keep the columns of one bulk upsert below the SQLite parameter limit. */
    private const WRITE_BATCH = 50;

    public function __construct(
        private MediaTypeRegistry $types,
        private ProviderRegistry $providers,
        private ProgressTotals $totals,
        private IssueCardCache $cards,
        private IssueUpdates $updates,
    ) {}

    /** @return list<IssueEntry> */
    public function index(MediaItem $comic, ?MediaSummary $selected = null): array
    {
        return $this->updates->prepare($comic, $selected)->index ?? [];
    }

    /**
     * @param  array<string, mixed>|null  $incoming
     * @return array<string, mixed>|null
     */
    public function retainLength(MediaItem $comic, ?array $incoming): ?array
    {
        $length = ItemMetadata::issueCount($comic);

        return $length === null ? $incoming : ItemMetadata::forIssueCount($incoming, $length);
    }

    /** Volumes saved before issues were supported can have a count but no children. */
    public function ensure(MediaItem $comic): void
    {
        $total = $this->totals->of($comic);
        if ($total === null || IssueOrder::complete([$comic->id => $total]) === []) {
            $this->refresh($comic, $this->index($comic));
        }
    }

    /** @param list<IssueEntry>|list<MediaSummary> $index */
    public function refresh(MediaItem $comic, array $index): void
    {
        $readers = $this->sync($comic, $index);
        if ($readers !== null) {
            Event::dispatch(new TitleRefreshed($comic->id, readers: $readers));
        }
    }

    /** Reconcile the complete order already seen on the page before choosing the next issue. */
    public function prepareNext(MediaItem $comic): void
    {
        $provider = $this->providers->forType($this->types->get($comic->type));
        $index = $provider instanceof SupportsIssues ? $provider->datedIndex($comic->provider_ref) : [];
        if ($index === [] && $provider instanceof SupportsIssues) {
            $index = $provider->issueIndex($comic->provider_ref);
        }
        if ($index !== [] && ! IssueOrder::matches($comic, $index)) {
            $this->refresh($comic, $index);
        } else {
            $this->ensure($comic);
            $this->applyKnown($comic);
        }
    }

    /** Apply dates learned since the last write before choosing a part to mark. */
    public function applyKnown(MediaItem $comic): void
    {
        $this->storeKnown($comic, $this->cards->known($comic->provider, $comic->provider_ref));
    }

    public function existing(MediaItem $issue): MediaItem
    {
        $comic = $issue->parent()->firstOrFail();
        $card = $this->cards->known($comic->provider, $comic->provider_ref)[$issue->provider_ref] ?? null;
        if ($card === null) {
            return $issue;
        }

        // A confirmation for this issue must not change earlier release dates.
        $this->storeKnown($comic, [$issue->provider_ref => $card]);

        return $issue->refresh();
    }

    /** The detail endpoint confirmed the issue still belongs to this volume. */
    public function hydrate(MediaItem $comic, MediaSummary $summary): MediaItem
    {
        $known = $this->cards->known($comic->provider, $comic->provider_ref);
        $current = IssuePublication::of($summary)->withFallback($known[$summary->ref] ?? null);
        unset($known[$summary->ref]);
        $this->storeKnown($comic, $known);

        $issue = MediaItem::query()->where('parent_id', $comic->id)->where('provider_ref', $summary->ref)->first();
        if ($issue === null || $issue->gone_at !== null || $issue->number !== $summary->number) {
            $this->refresh($comic, $this->index($comic, $summary));
            $issue = MediaItem::query()->where('parent_id', $comic->id)->where('provider_ref', $summary->ref)->whereNull('gone_at')->firstOrFail();
        }

        $this->updateDetails($issue, $summary, $current);

        return $issue;
    }

    /** Reordering or retiring siblings belongs to a complete series refresh. */
    public function updateDetails(MediaItem $issue, MediaSummary $summary, ?IssuePublication $current = null): void
    {
        $current ??= IssuePublication::of($summary);
        $issue->fill([
            'title' => $this->title($summary, $issue),
            'metadata' => ItemMetadata::forIssue($issue, $summary),
            'year' => $summary->year ?? $issue->year,
            'release_date' => $current->releaseDate($issue),
            'poster_path' => $current->posterPath ?? $issue->poster_path,
            'refreshed_at' => now(),
        ])->save();
        if ($issue->wasChanged('release_date') && $issue->parent_id !== null) {
            Event::dispatch(new TitleRefreshed($issue->parent_id));
        }
    }

    /** Confirm just the earlier issues before offering a first-time reader the choice to skip them. */
    public function prepareEarlier(MediaItem $issue): bool
    {
        $position = $issue->number ?? 0;
        if ($position < 2 || ! $this->types->isIssue($issue->type)) {
            return false;
        }

        $comic = $issue->parent()->firstOrFail();
        $earlier = MediaItem::query()->where('parent_id', $comic->id)->whereNull('gone_at')
            ->where('number', '<', $position)->orderBy('number')->get(['provider_ref', 'release_date', 'refreshed_at']);
        if ($earlier->count() !== $position - 1) {
            return false;
        }
        $provider = $this->providers->forType($this->types->get($comic->type));
        if (! $provider instanceof SupportsIssues) {
            return false;
        }

        return (new ProviderCalls)->attempt(function () use ($provider, $comic, $earlier, $position, $issue): bool {
            $ref = $comic->provider_ref;
            $index = $provider->datedIndex($ref);
            if ($index === [] && $earlier->every(fn (MediaItem $part): bool => $part->release_date !== null || $part->refreshed_at !== null)) {
                return true;
            }

            $index = $index ?: $provider->issueIndex($ref);
            if (! isset($index[$position - 1]) || $ref.':'.$index[$position - 1]->id !== $issue->provider_ref) {
                return false;
            }

            $missing = $known = [];
            foreach ($earlier as $offset => $part) {
                $entry = $index[$offset];
                if ($ref.':'.$entry->id !== $part->provider_ref) {
                    return false;
                }
                // A correction in either direction changes the opening gap.
                // Apply the same sale/cover precedence as on the shelf.
                if ($entry->releaseDate !== null) {
                    $known[$part->provider_ref] = IssuePublication::of($entry);
                } elseif ($part->release_date === null && $part->refreshed_at === null) {
                    $missing[] = $entry;
                }
            }

            // A confirmed row may have no date. A missing row fails the entire batch.
            if ($missing !== []) {
                foreach ($provider->completeIssueCards($ref, $missing) as $card) {
                    $known[$card->ref] = IssuePublication::of($card);
                }

                // That same page may also have corrected another issue in
                // the gap. Count it now, before asking for confirmation.
                $page = $this->cards->known($comic->provider, $ref);
                foreach ($earlier as $part) {
                    if (isset($page[$part->provider_ref])) {
                        $known[$part->provider_ref] = $page[$part->provider_ref];
                    }
                }
            }
            $this->storeKnown($comic, $known);

            return true;
        }, false);
    }

    /**
     * An already fetched page can fill missing release dates and artwork for the
     * next issue. Only a complete index may renumber or retire an issue.
     *
     * @param  array<string, IssuePublication>  $known  By full issue reference.
     */
    private function storeKnown(MediaItem $comic, array $known): void
    {
        if ($known === []) {
            return;
        }

        $changed = DB::transaction(function () use ($comic, $known): bool {
            $parts = MediaItem::query()->where('parent_id', $comic->id)->whereNull('gone_at')
                ->whereIn('provider_ref', array_keys($known))
                ->get(['id', 'type', 'provider', 'provider_ref', 'title', 'release_date', 'poster_path', 'metadata']);
            $rows = [];
            $datesChanged = false;
            foreach ($parts as $part) {
                $entry = $known[$part->provider_ref] ?? null;
                if ($entry === null) {
                    continue;
                }
                $part->fill([
                    'release_date' => $entry->releaseDate($part),
                    'metadata' => ItemMetadata::forIssue($part, $entry),
                    'poster_path' => $part->poster_path ?? $entry->posterPath,
                ]);
                if ($part->isDirty()) {
                    $rows[] = $part->getAttributes();
                    $datesChanged = $datesChanged || $part->isDirty('release_date');
                }
            }

            foreach (array_chunk($rows, self::WRITE_BATCH) as $page) {
                MediaItem::query()->upsert($page, ['id'], ['release_date', 'poster_path', 'metadata']);
            }

            return $datesChanged;
        });

        if ($changed) {
            Event::dispatch(new TitleRefreshed($comic->id));
        }
    }

    /** @return list<MediaSummary> */
    public function complete(MediaItem $comic): array
    {
        $provider = $this->providers->forType($this->types->get($comic->type));
        if (! $provider instanceof SupportsIssues || ($index = $provider->issueIndex($comic->provider_ref)) === []) {
            throw ProviderException::unusableAnswer($comic->provider, 'issues');
        }

        return $provider->completeIssueCards($comic->provider_ref, $index);
    }

    /**
     * Only a complete index may retire an issue. The printed number can change
     * independently of both reading order and identity. Keep any existing art
     * and dates when the volume supplies only a list of numbers.
     *
     * @param  list<IssueEntry>|list<MediaSummary>  $index
     * @return list<int>|null Readers whose counters changed with the order, null for an unchanged listing.
     */
    public function sync(MediaItem $comic, array $index, ?int $reportedLength = null): ?array
    {
        if ($index === [] && $reportedLength === null) {
            return null;
        }

        return DB::transaction(function () use ($comic, $index, $reportedLength): ?array {
            // A second request can replace the order while this one waits for the provider.
            $comic->refresh();
            $length = ItemMetadata::issueCount($comic);
            if ($index === []) {
                // A count alone can update a volume without a local order.
                if ($reportedLength === $length || $comic->children()->exists()) {
                    return null;
                }
                IssueReleaseChecks::beforeCountChange($comic, $length);
                $change = new IssueOrderChanging($comic, 0);
                Event::dispatch($change);
                $comic->update(['metadata' => ItemMetadata::forIssueCount($comic->metadata, $reportedLength)]);

                return $change->readers();
            }

            $countChanged = $length !== count($index);
            $stored = MediaItem::query()->where('parent_id', $comic->id)->orderBy('number')->get()->keyBy('provider_ref');
            $previous = array_values($stored->whereNull('gone_at')->all());
            $knownRefs = array_values($stored->map(fn (MediaItem $part): string => $part->provider_ref)->all());
            $reordered = $previous !== [] && array_column($previous, 'source_id') !== array_map(
                fn (IssueEntry|MediaSummary $entry): ?string => $entry instanceof IssueEntry ? $entry->id : $entry->sourceId,
                $index,
            );
            $change = null;
            if ($length !== null && ($reordered || $countChanged)) {
                $complete = $previous !== [] && IssueOrder::complete([$comic->id => $length]) !== [];
                $change = new IssueOrderChanging($comic, $complete ? $length : 0);
                Event::dispatch($change);
            }
            if ($countChanged) {
                $comic->update(['metadata' => ItemMetadata::forIssueCount($comic->metadata, count($index))]);
            }
            $childType = $this->types->get($comic->type)->childType;
            $rows = $order = [];
            $columns = ['source_id', 'number', 'title', 'metadata', 'gone_at', 'release_date', 'poster_path'];
            if ($index[0] instanceof MediaSummary) {
                array_push($columns, 'year', 'refreshed_at');
            }

            foreach ($index as $position => $entry) {
                $card = $entry instanceof MediaSummary ? $entry : null;
                $id = $entry instanceof IssueEntry ? $entry->id : $entry->sourceId;
                $ref = $comic->provider_ref.':'.$id;
                $order[] = $ref;
                $existing = $stored->pull($ref);
                $changes = ['source_id' => $id, ...$this->changes($entry, $position, $existing)];
                if ($existing !== null && ! $existing->forceFill($changes)->isDirty() && ($card === null || $existing->refreshed_at !== null)) {
                    continue;
                }

                $rows[] = [
                    'parent_id' => $comic->id,
                    'type' => $childType,
                    'provider' => $comic->provider,
                    'provider_ref' => $ref,
                    ...$changes,
                    'release_date' => $comic->fromDateTime($changes['release_date']),
                    'metadata' => json_encode($changes['metadata'], JSON_THROW_ON_ERROR),
                    ...($card === null ? [] : ['refreshed_at' => now()]),
                ];
            }

            if ($previous === [] || $reordered || $countChanged) {
                $arrivals = IssueReleaseChecks::pending($comic, $order, $knownRefs, $length);
                IssueReleaseChecks::remember([$comic->id => $arrivals]);
            }

            try {
                foreach (array_chunk($rows, self::WRITE_BATCH) as $page) {
                    MediaItem::query()->upsert($page, ['type', 'provider_ref', 'provider'], $columns);
                }
            } catch (UniqueConstraintViolationException) {
                // A source id already belongs to a different reference.
                // Keep both libraries intact until the provider is consistent.
                throw ProviderException::unusableAnswer($comic->provider, 'issues');
            }
            $retired = 0;
            if ($stored->isNotEmpty()) {
                $retired = MediaItem::query()->whereKey($stored->modelKeys())->whereNull('gone_at')->update(['gone_at' => now()]);
            }

            return $countChanged || $rows !== [] || $retired > 0 ? $change?->readers() ?? [] : null;
        });
    }

    private function title(IssueEntry|MediaSummary $entry, ?MediaItem $stored): string
    {
        $printed = $entry instanceof IssueEntry ? $entry->number : $entry->issueNumber;
        $previous = $stored === null ? null : ItemMetadata::issueNumber($stored);
        $title = $entry->title;
        // A sparse refresh can confirm the order without supplying titles.
        // Never carry an old number forward as if it were the title.
        if ($printed !== null && $title === IssueEntry::numberedTitle($printed)
            && $stored !== null && $previous !== null && $stored->title !== IssueEntry::numberedTitle($previous)) {
            $title = $stored->title;
        }

        return $title;
    }

    /** @return array<string, mixed> */
    private function changes(IssueEntry|MediaSummary $entry, int $position, ?MediaItem $stored): array
    {
        return [
            'number' => $position + 1,
            'title' => $this->title($entry, $stored),
            'metadata' => ItemMetadata::forIssue($stored, $entry),
            'gone_at' => null,
            'release_date' => IssuePublication::of($entry)->releaseDate($stored),
            'poster_path' => $entry->posterPath ?? $stored?->poster_path,
            ...($entry instanceof MediaSummary ? ['year' => $entry->year] : []),
        ];
    }
}
