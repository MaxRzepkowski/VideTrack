<?php

namespace App\Actions\Media;

use App\Catalog\Data\MediaSummary;
use App\Catalog\EpisodeMatch;
use App\Catalog\Hierarchy;
use App\Catalog\MediaItemSummaries;
use App\Http\Data\ArchivedTitle;
use App\Http\Data\EpisodeChoice;
use App\Library\LibraryHolders;
use App\Models\MediaItem;
use App\Models\User;

/**
 * The archive page: every title in the user's library its data source no
 * longer has, most recently dropped first. The cards show what the user keeps
 * on each; removing all of it lets the next refresh delete the title.
 */
final readonly class BuildArchivedTitles
{
    public function __construct(
        private LibraryHolders $holders,
        private Hierarchy $hierarchy,
        private MediaItemSummaries $cards,
    ) {}

    /**
     * @return array{titles: list<ArchivedTitle>, parts: list<ArchivedTitle>, choices: array<string, list<EpisodeChoice>>}
     */
    public function execute(User $user): array
    {
        return ['titles' => $this->titles($user), ...$this->parts($user)];
    }

    /** @return list<ArchivedTitle> */
    private function titles(User $user): array
    {
        $roots = MediaItem::query()
            ->whereNull('parent_id')
            ->whereNotNull('gone_at')
            ->orderByDesc('gone_at')
            ->get();

        // Whole trees count: a show is the user's when they hold any episode.
        $rootOf = $this->hierarchy->treesOf($roots->modelKeys());
        $held = array_flip($this->holders->heldBy($user->id, collect(array_keys($rootOf)))
            ->map(fn (int $id): int => $rootOf[$id])
            ->all());

        return array_values($roots
            ->filter(fn (MediaItem $root): bool => isset($held[$root->id]))
            ->map(fn (MediaItem $root): ArchivedTitle => new ArchivedTitle(MediaItemSummaries::summary($root), $root->gone_at?->toIso8601String()))
            ->all());
    }

    /**
     * Only a mark on the part itself earns a card. Every archived episode of
     * a show shares one list of destinations, including its specials.
     *
     * @return array{parts: list<ArchivedTitle>, choices: array<string, list<EpisodeChoice>>}
     */
    private function parts(User $user): array
    {
        $held = MediaItem::query()->whereNotNull('parent_id')->whereNotNull('gone_at')
            ->whereIn('id', $this->holders->itemsHeldBy($user->id))
            ->with('parent.parent')->orderByDesc('gone_at')->orderBy('id')->get();

        $shows = [];
        foreach ($held as $part) {
            $show = $this->hierarchy->loadedRootOf($part);
            if ($part->type === 'episode' && $show->gone_at === null) {
                $shows[$show->id] = $show->provider_ref;
            }
        }

        $episodes = $this->destinations(array_keys($shows));
        $choices = [];
        $byDay = [];
        foreach ($episodes as $showId => $items) {
            foreach ($items as $item) {
                $season = $item->parent?->number;
                if ($season !== null && $item->number !== null) {
                    $choices[MediaSummary::keyOf('show', $shows[$showId])][] = new EpisodeChoice(
                        $item->id, $item->provider_ref, $season, $item->number, $item->titleIn(MediaItemSummaries::locale()),
                    );
                    if ($item->release_date !== null) {
                        $byDay[$showId][$item->release_date->toDateString()][] = $item;
                    }
                }
            }
        }

        $parts = [];
        foreach ($held as $part) {
            $show = $this->hierarchy->loadedRootOf($part);
            $pair = $part->type === 'episode' && $part->release_date !== null
                ? EpisodeMatch::unique($part, $byDay[$show->id][$part->release_date->toDateString()] ?? [])
                : null;
            $parts[] = new ArchivedTitle($this->cards->inContext($part), $part->gone_at?->toIso8601String(), $pair?->id);
        }

        return ['parts' => $parts, 'choices' => $choices];
    }

    /**
     * @param  list<int>  $showIds
     * @return array<int, list<MediaItem>>
     */
    private function destinations(array $showIds): array
    {
        if ($showIds === []) {
            return [];
        }

        $items = MediaItem::query()->whereIn('id', $this->hierarchy->treeIdsQuery($showIds))
            ->where('type', 'episode')->whereNull('gone_at')->whereNotNull('number')
            ->with('parent.parent')->get()->sortBy(['parent.number', 'number']);

        $episodes = [];
        foreach ($items as $item) {
            if ($item->parent?->gone_at === null && $item->parent?->number !== null) {
                $episodes[$this->hierarchy->loadedRootOf($item)->id][] = $item;
            }
        }

        return $episodes;
    }
}
