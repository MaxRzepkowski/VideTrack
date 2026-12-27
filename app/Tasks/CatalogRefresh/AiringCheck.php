<?php

namespace App\Tasks\CatalogRefresh;

use App\Catalog\Data\MediaSummary;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderRegistry;
use App\Models\MediaItem;
use App\Support\ExternalServiceException;

/**
 * Whether a just refreshed tree agrees with what its title's own details say
 * of the latest and the next part to air. The tree's parts may come from a
 * batched answer the provider serves older than the title's details; this
 * names the trees where that shows.
 */
final readonly class AiringCheck
{
    public function __construct(
        private ProviderRegistry $providers,
        private MediaTypeRegistry $types,
    ) {}

    /** What disagrees, worded for the run's details; null when nothing does. */
    public function disagreement(MediaItem $root, string $locale): ?string
    {
        // The details were fetched by the refresh a moment ago, in the same
        // fresh scope: reading them again asks nothing. A measurement never
        // fails the refresh it watches.
        try {
            $details = $this->providers->forType($this->types->get($root->type))->details($root->type, $root->provider_ref, $locale);
        } catch (ExternalServiceException) {
            return null;
        }

        $airing = $details->airingEpisodes();

        if ($airing === []) {
            return null;
        }

        $stored = MediaItem::query()
            ->where('provider', $root->provider)
            ->whereIn('type', array_map(fn (MediaSummary $part): string => $part->type, $airing))
            ->whereIn('provider_ref', array_map(fn (MediaSummary $part): string => $part->ref, $airing))
            ->get()
            ->keyBy('provider_ref');

        $disagreements = [];

        foreach ($airing as $part) {
            $date = $stored->get($part->ref)?->release_date?->toDateString();

            if (! $stored->has($part->ref) || $date !== $part->releaseDate) {
                $undated = __('tasks.airing_undated');
                $disagreements[] = __('tasks.airing_differs', [
                    'part' => $part->ref,
                    'title_date' => $part->releaseDate ?? $undated,
                    'stored_date' => $stored->has($part->ref) ? ($date ?? $undated) : __('tasks.airing_missing'),
                ]);
            }
        }

        if ($disagreements === []) {
            return null;
        }

        return __('tasks.note_airing_disagrees', [
            'title' => "{$root->type}:{$root->provider_ref} ({$root->title})",
            'parts' => implode('; ', $disagreements),
        ]);
    }
}
