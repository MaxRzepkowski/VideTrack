<?php

namespace App\Catalog;

use App\Catalog\Contracts\SupportsIssues;
use App\Catalog\Data\IssuePublication;
use App\Catalog\Data\IssueUpdate;
use App\Catalog\Data\MediaSummary;
use App\Models\MediaItem;

/**
 * The volume's compact list knows the order but not the publication dates.
 * Confirm only the additions, by page, before any write. On a partial reply
 * keep the old order so the next refresh can discover them again.
 */
final readonly class IssueUpdates
{
    public function __construct(
        private MediaTypeRegistry $types,
        private ProviderRegistry $providers,
        private IssueCardCache $cards,
    ) {}

    /** Fill gaps in the original listing independently of new-release delivery. */
    public function forRefresh(MediaItem $root): ?IssueUpdate
    {
        $update = $this->prepare($root);
        if ($update === null || $update->index === [] || $update->added !== []) {
            return $update;
        }

        $dated = $root->children()->whereNotNull('release_date')->get(['provider_ref'])->keyBy('provider_ref');
        $ref = $root->provider_ref;
        $known = $this->cards->known($root->provider, $ref);
        $missing = [];
        foreach (array_reverse($update->index) as $entry) {
            $key = $ref.':'.$entry->id;
            if ($entry->releaseDate === null && ! isset($dated[$key]) && ! isset($known[$key])) {
                $missing[] = $entry;
            }
        }
        $provider = $this->providers->forType($this->types->get($root->type));
        if ($missing === [] || ! $provider instanceof SupportsIssues) {
            return $update;
        }

        // One batch per pass. The last numbers are the likeliest to be
        // upcoming. A missing date must never turn the archive into arrivals.
        $provider->issueCards($ref, $missing);

        return new IssueUpdate($provider->datedIndex($ref));
    }

    public function prepare(MediaItem $root, ?MediaSummary $selected = null): ?IssueUpdate
    {
        if (! $this->types->hasIssues($root->type)) {
            return null;
        }
        $provider = $this->providers->forType($this->types->get($root->type));
        if (! $provider instanceof SupportsIssues) {
            return null;
        }

        $ref = $root->provider_ref;
        $index = $provider->issueIndex($ref);
        if ($index === []) {
            return new IssueUpdate([]);
        }

        $byRef = [];
        foreach ($index as $entry) {
            $byRef[$ref.':'.$entry->id] = $entry;
        }
        $stored = $root->children()->get(['provider_ref']);
        $pending = IssueReleaseChecks::pending($root, array_keys($byRef),
            array_values($stored->map(fn (MediaItem $part): string => $part->provider_ref)->all()), ItemMetadata::issueCount($root));
        $new = array_intersect_key($byRef, array_flip($pending));
        if ($selected !== null) {
            // Saving an individual issue already fetched its details. Only
            // siblings first discovered with it still need their dates.
            unset($new[$selected->ref]);
        }
        if ($new === []) {
            return new IssueUpdate($index);
        }

        $cards = $provider->completeIssueCards($ref, array_values($new));
        $byRef = array_column($cards, null, 'ref');
        foreach ($index as $position => $entry) {
            $key = $ref.':'.$entry->id;
            if (isset($new[$key])) {
                $card = $byRef[$key] ?? throw ProviderException::unusableAnswer($root->provider, 'issues');
                $index[$position] = $entry->withPublication(IssuePublication::of($card));
            }
        }

        return new IssueUpdate($index, array_keys($new));
    }
}
