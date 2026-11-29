<?php

namespace App\Library;

use App\Catalog\MediaTypeRegistry;
use App\Models\MediaItem;

/**
 * How long a playback of a title runs as the catalog has it, for a source
 * that says how far in it got but not of what length. A film or an episode
 * only: a type counting its own progress (a game's minutes) keeps a runtime
 * that is no playback's length.
 */
final readonly class CatalogRuntime
{
    private const SECONDS_PER_MINUTE = 60;

    public function __construct(private MediaTypeRegistry $types) {}

    /** In seconds; null when the catalog does not know it. */
    public function seconds(MediaItem $item): ?int
    {
        if ($item->runtime === null || $item->runtime <= 0 || $this->types->get($item->type)->progressUnit !== null) {
            return null;
        }

        return $item->runtime * self::SECONDS_PER_MINUTE;
    }
}
