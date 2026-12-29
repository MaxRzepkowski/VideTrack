<?php

namespace App\Http;

use App\Catalog\MediaTypeRegistry;

/**
 * Where a card leads, whatever its depth: a root to its title page, a part of
 * a hierarchy (a season, an episode) to its own page under the root's. Apart
 * from {@see TitlePages}, which answers for roots by route name alone: a
 * part's depth takes the type registry.
 */
final readonly class CardPages
{
    public function __construct(private MediaTypeRegistry $types) {}

    /** The page of a card, as a path; a type this instance does not know leads to search. */
    public function path(string $type, string $ref): string
    {
        if (! $this->types->has($type)) {
            return route('search', absolute: false);
        }

        $depth = count($this->types->lineage($type)) - 1;

        if ($depth === 0) {
            return TitlePages::path($type, $ref);
        }

        // The ref follows the route's order, even when the last part is
        // an issue id rather than a season or episode number.
        $parts = explode(':', $ref);

        return count($parts) === $depth + 1 && ! in_array('', $parts, true)
            ? route("{$type}.details", $parts, absolute: false)
            : route('search', absolute: false);
    }
}
