<?php

namespace App\Catalog;

use App\Catalog\Contracts\SupportsHierarchy;
use App\Catalog\Data\MediaSummary;
use App\Catalog\Data\PartBranch;
use App\Catalog\Data\PartChanges;
use App\Events\Media\EpisodeCopiesFound;
use App\Models\MediaItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Resolve the whole tree before changing any position. An episode can
 * cross a season boundary and two parts can exchange their unique refs.
 */
final readonly class PartIdentity
{
    public function __construct(
        private Hierarchy $hierarchy,
        private MediaTypeRegistry $types,
        private ProviderRegistry $providers,
        private ExternalIdMemory $externalIds,
    ) {}

    /** @param  non-empty-list<PartBranch>  $branches */
    public function prepare(MediaItem $root, array $branches): PartChanges
    {
        $stored = MediaItem::query()->whereIn('id', $this->hierarchy->treeIdsQuery([$root->id]))
            ->whereKeyNot($root->id)->get()->keyBy(fn (MediaItem $item): int => $item->id)->all();
        $incoming = $this->positions($branches);
        $matched = $this->match($stored, $incoming);
        $listed = [$root->id => true];
        $destinations = [];

        foreach ($matched as $key => $item) {
            $branch = $incoming[$key];
            $destinations[$item->id] = $branch->summary->ref;

            // An empty answer for a season says nothing about its episodes.
            if ($branch->children !== []) {
                $listed[$item->id] = true;
            }
        }

        $vanished = [];
        $archive = [];
        $previouslyGone = [];
        foreach ($stored as $item) {
            if (isset($destinations[$item->id])) {
                continue;
            }

            if ($item->gone_at !== null) {
                $previouslyGone[$item->id] = $item;
            } elseif ($item->parent_id !== null && isset($listed[$item->parent_id])) {
                $vanished[$item->id] = true;
                $archive[$item->id] = $item;
            }
        }

        // A missing season releases its children's positions too. A moved
        // season with no listing keeps its children under its new address.
        $unlisted = [];
        foreach ($stored as $item) {
            if ($item->parent_id === null || isset($archive[$item->id]) || isset($destinations[$item->id]) || $item->gone_at !== null) {
                continue;
            }

            $parent = $stored[$item->parent_id] ?? null;
            if ($parent === null) {
                continue;
            }

            if (isset($archive[$parent->id])) {
                $archive[$item->id] = $item;

                continue;
            }

            $unlisted[] = $item;
            if (isset($destinations[$parent->id]) && $destinations[$parent->id] !== $parent->provider_ref) {
                $provider = $this->providers->forType($this->types->get($parent->type));
                if ($provider instanceof SupportsHierarchy && $item->number !== null) {
                    $ref = $provider->childRef($parent->type, $destinations[$parent->id], $item->number);
                    if ($ref !== null) {
                        $destinations[$item->id] = $ref;
                    }
                }
            }
        }

        $pairs = EpisodeMatch::replacements(array_values($archive + $previouslyGone), $incoming, $unlisted);
        foreach ($this->available($pairs, $matched) as $key => $original) {
            $matched[$key] = $original;
            $destinations[$original->id] = $incoming[$key]->summary->ref;
            unset($vanished[$original->id], $archive[$original->id], $previouslyGone[$original->id]);
        }

        $this->releasePositions($stored, $destinations, array_keys($archive), $matched);

        // The last holder may have moved their history since the last
        // refresh. Recheck these without reporting another removal.
        $cleanup = [];
        foreach ($previouslyGone as $item) {
            $cleanup[$item->type][] = $item->id;
        }

        return new PartChanges($matched, array_keys($vanished), $cleanup, array_keys($archive));
    }

    /**
     * The library may retire an unused copy inside this same transaction.
     * A surviving row always keeps its own identity.
     *
     * @param  array<string, MediaItem>  $pairs
     * @param  array<string, MediaItem>  $matched
     * @return array<string, MediaItem>
     */
    private function available(array $pairs, array $matched): array
    {
        $copies = [];
        foreach ($pairs as $key => $original) {
            if (isset($matched[$key])) {
                $copies[$original->id] = $matched[$key]->id;
            }
        }
        if ($copies === []) {
            return $pairs;
        }

        Event::dispatch(new EpisodeCopiesFound($copies));
        $remaining = MediaItem::query()->whereKey(array_values($copies))->pluck('id', 'id');
        foreach ($pairs as $key => $original) {
            if (isset($copies[$original->id]) && $remaining->has($copies[$original->id])) {
                unset($pairs[$key]);
            }
        }

        return $pairs;
    }

    /**
     * @param  list<PartBranch>  $branches
     * @return array<string, PartBranch>
     */
    private function positions(array $branches): array
    {
        $positions = [];
        foreach ($branches as $branch) {
            $summary = $branch->summary;
            $key = $summary->key();
            if (isset($positions[$key]) && ($positions[$key]->summary->sourceId ?? null) !== ($summary->sourceId ?? null)) {
                throw ProviderException::unusableAnswer($this->providers->serviceName($summary->provider), $summary->ref);
            }
            $positions[$key] = $branch;
            $positions += $this->positions($branch->children);
        }

        return $positions;
    }

    /**
     * @param  array<int, MediaItem>  $stored
     * @param  array<string, PartBranch>  $incoming
     * @return array<string, MediaItem>
     */
    private function match(array $stored, array $incoming): array
    {
        $bySource = $byPosition = [];
        foreach ($stored as $part) {
            if ($part->source_id !== null) {
                $bySource[$part->type][$part->source_id] = $part;
            }
            $byPosition[MediaSummary::keyOf($part->type, $part->provider_ref)] = $part;
        }

        $matched = $taken = $seen = [];
        foreach ($incoming as $key => $branch) {
            $summary = $branch->summary;
            $id = $summary->sourceId ?? null;
            if ($id === null) {
                continue;
            }
            if (isset($seen[$summary->type][$id])) {
                throw ProviderException::unusableAnswer($this->providers->serviceName($summary->provider), $summary->ref);
            }
            $seen[$summary->type][$id] = true;
            $part = $bySource[$summary->type][$id] ?? null;
            if ($part !== null) {
                $matched[$key] = $part;
                $taken[$part->id] = true;
            }
        }

        // A number is evidence only after every stable identity has had
        // first choice, including the ones crossing season boundaries.
        foreach (array_diff_key($incoming, $matched) as $key => $branch) {
            $part = $byPosition[$key] ?? null;
            if ($part !== null && ! isset($taken[$part->id]) && $this->samePosition($part, $branch->summary)) {
                $matched[$key] = $part;
            }
        }

        return $matched;
    }

    private function samePosition(MediaItem $item, MediaSummary $summary): bool
    {
        if (! $this->types->get($item->type)->hasSourceId) {
            return true;
        }

        $id = $summary->sourceId ?? null;
        if ($item->source_id !== null && $id !== null) {
            return false;
        }

        return ($summary->releaseDate !== null || $id === null)
            && $item->release_date?->toDateString() === $summary->releaseDate
            && Matching::samePartTitle($item->title, $summary->title);
    }

    /**
     * @param  array<int, MediaItem>  $stored
     * @param  array<int, string>  $destinations
     * @param  list<int>  $archive
     * @param  array<string, MediaItem>  $matched
     */
    private function releasePositions(array $stored, array $destinations, array $archive, array $matched): void
    {
        $moves = [];
        $links = [];
        foreach ($destinations as $id => $ref) {
            $part = $stored[$id];
            if ($part->provider_ref !== $ref) {
                $moves[$id] = $ref;
                $links[$part->provider][$part->type][$part->provider_ref] = $ref;
            }
        }

        if ($archive !== []) {
            foreach ($archive as $id) {
                $part = $stored[$id];
                $links[$part->provider][$part->type][$part->provider_ref] = null;
            }
            MediaItem::query()->whereKey($archive)->update([
                'provider_ref' => DB::raw("'archived-' || id"),
                'gone_at' => now(),
            ]);
        }

        if ($moves !== []) {
            MediaItem::query()->whereKey(array_keys($moves))->update(['provider_ref' => DB::raw("'moving-' || id")]);
            // Listed parts get their final ref with the rest of their metadata.
            // Only the children of a season with an empty answer need a separate write.
            $unlisted = [];
            foreach ($moves as $id => $ref) {
                $item = $stored[$id];
                if (! isset($matched[MediaSummary::keyOf($item->type, $ref)])) {
                    $unlisted[] = [...$item->getAttributes(), 'provider_ref' => $ref];
                }
            }
            if ($unlisted !== []) {
                MediaItem::query()->upsert($unlisted, ['id'], ['provider_ref']);
            }
        }

        $this->externalIds->relocate($links);
    }
}
