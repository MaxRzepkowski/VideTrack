<?php

namespace App\Catalog;

use App\Catalog\Contracts\SupportsHierarchy;
use App\Catalog\Data\MediaSummary;
use App\Catalog\Data\ResolvedMedia;

/**
 * The way between a root and what hangs below it: a descendant's ref from its
 * root's ref and the numbers on the way down (season 2, then episode 5), and
 * the root back from a descendant's ref. The provider composes every step: ref
 * encoding is its own, and nothing outside it may build one or take one apart.
 * An import that glued "show:season:episode" itself would break the day the
 * encoding changed.
 */
final readonly class HierarchyPath
{
    public function __construct(
        private MediaTypeRegistry $types,
        private ProviderRegistry $providers,
        private Hierarchy $hierarchy,
    ) {}

    /**
     * An episode of a show by its season and number; null when either is
     * unknown or the root is not a show.
     */
    public function episode(ResolvedMedia $show, ?int $season, ?int $episode): ?ResolvedMedia
    {
        if ($season === null || $episode === null || $show->type !== MediaKind::Show->value) {
            return null;
        }

        return $this->descend($show->type, $show->ref, [$season, $episode]);
    }

    /**
     * Every episode of a show as its provider lists them; none when the
     * root is not a show or the provider keeps no hierarchy.
     *
     * @return list<MediaSummary>
     */
    public function episodes(ResolvedMedia $show, string $locale): array
    {
        if ($show->type !== MediaKind::Show->value || ! $this->types->has($show->type)) {
            return [];
        }

        $provider = $this->providers->forType($this->types->get($show->type));

        return $provider instanceof SupportsHierarchy ? $provider->leaves($show->type, $show->ref, $locale) : [];
    }

    /**
     * The same episodes without the specials: what marking the show watched
     * covers.
     *
     * @return list<MediaSummary>
     */
    public function regularEpisodes(ResolvedMedia $show, string $locale): array
    {
        return array_values(array_filter(
            $this->episodes($show, $locale),
            fn (MediaSummary $episode): bool => ! $this->hierarchy->isSpecialsChild($show->type, $episode->seasonNumber),
        ));
    }

    /** The top of the hierarchy a position sits in, as the provider composed its ref: itself for a root. */
    public function rootOf(string $type, string $ref): ResolvedMedia
    {
        $definition = $this->types->get($type);

        while ($definition->parentType !== null) {
            $provider = $this->providers->forType($definition);
            $parentRef = $provider instanceof SupportsHierarchy ? $provider->parentRef($definition->code, $ref) : null;

            if ($parentRef === null) {
                break;
            }

            $definition = $this->types->get($definition->parentType);
            $ref = $parentRef;
        }

        return new ResolvedMedia($definition->code, $ref);
    }

    /**
     * Null when a step leads nowhere: the type has no children here, or the
     * provider cannot compose the ref.
     *
     * @param  list<int>  $numbers
     */
    public function descend(string $rootType, string $rootRef, array $numbers): ?ResolvedMedia
    {
        if (! $this->types->has($rootType)) {
            return null;
        }

        $provider = $this->providers->forType($this->types->get($rootType));
        $type = $rootType;
        $ref = $rootRef;

        foreach ($numbers as $number) {
            $child = $this->types->get($type)->childType;

            if ($child === null || ! $this->types->has($child) || ! $provider instanceof SupportsHierarchy) {
                return null;
            }

            $ref = $provider->childRef($type, $ref, $number);

            if ($ref === null) {
                return null;
            }

            $type = $child;
        }

        return new ResolvedMedia($type, $ref);
    }
}
