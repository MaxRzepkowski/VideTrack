<?php

namespace App\Catalog;

use App\Catalog\Contracts\SupportsIsbnLookup;
use App\Catalog\Data\ResolvedMedia;

/**
 * "A Jellyfin server says imdb tt0133093 just finished" → `movie:603`.
 *
 * Shared by incoming webhooks and imports, which is why it lives in the
 * media core rather than in the scrobble package. Strategies run in
 * order of certainty: an id we already speak costs nothing, a foreign id
 * costs one provider call the first time and nothing ever after.
 *
 * Deliberately no title matching. Guessing a title from a string is a
 * per-source decision with per-source consequences, so the sources that want
 * it bring their own; the framework only ever resolves identifiers.
 */
final readonly class ExternalIdResolver
{
    public function __construct(
        private MediaTypeRegistry $types,
        private ProviderRegistry $providers,
        private ExternalRefLookup $externalRefs,
        private HierarchyPath $hierarchy,
        private ExternalIdMemory $memory,
        private StoredPositions $positions,
    ) {}

    /**
     * @param  array<string, string>  $externalIds  source => id, naming the item
     *                                              the event is about
     * @param  MediaKind  $mediaKind  what the sender thinks it is: movie, show,
     *                                episode, game, book, manga…
     * @param  string  $locale  the language a title first met is persisted in
     * @param  array<string, string>  $seriesExternalIds  the show's own ids, on an
     *                                                    episode whose sender knows them
     *
     * @throws ProviderException|ProviderRejected when no id could be asked about and none was known
     */
    public function resolve(
        array $externalIds,
        MediaKind $mediaKind,
        string $locale,
        ?int $season = null,
        ?int $episode = null,
        array $seriesExternalIds = [],
    ): ?ResolvedMedia {
        $ids = $this->usable($externalIds);

        if ($mediaKind === MediaKind::Episode) {
            return $this->resolveEpisode($ids, $this->usable($seriesExternalIds), $season, $episode, $locale);
        }

        // External sources supply seasons as a show id and a number.
        if ($mediaKind === MediaKind::Season) {
            $show = $season === null ? null : $this->first($this->usable($seriesExternalIds), MediaKind::Show, $locale);

            return $show === null ? null : $this->hierarchy->descend($show->type, $show->ref, [$season]);
        }

        return $this->first($ids, $mediaKind, $locale);
    }

    /**
     * Whether imports and webhooks carry the item's own external ids.
     */
    public static function hasOwnIds(MediaKind $mediaKind): bool
    {
        return $mediaKind !== MediaKind::Season;
    }

    /**
     * Asks together about the foreign ids of many items of one kind that no
     * one has asked about yet, where the provider answers about many at once,
     * so resolving each item afterwards costs no request: what it knows is
     * mapped, what it does not is remembered as a miss, as if asked alone.
     * Ids of a source asked one at a time are left to resolve(). An item
     * known by our own provider's id needs nothing, and one an earlier source
     * already names is not asked about by the later ones.
     *
     * @param  list<array<string, string>>  $idBags  each item's source => id
     *
     * @throws ProviderException|ProviderRejected the provider could not be asked
     */
    public function prefetch(array $idBags, MediaKind $mediaKind): void
    {
        // Below a root an item is found through its show, never by its own ids alone.
        if (! $this->types->has($mediaKind->value) || ! $this->types->get($mediaKind->value)->isRoot()) {
            return;
        }

        $native = $this->nativeSource($mediaKind);
        $open = array_filter(array_map($this->usable(...), $idBags), fn (array $ids): bool => $ids !== [] && ($native === null || ! isset($ids[$native])));

        foreach ($this->sourcesFor($mediaKind) as $source) {
            // An ISBN is no id a provider translates: resolve() asks after the book itself.
            if ($source === ExternalIdSource::Isbn) {
                continue;
            }

            $ids = array_values(array_unique(array_filter(array_map(fn (array $bag): ?string => $bag[$source->value] ?? null, $open))));
            $mapped = $this->memory->mapped($source, $ids, $mediaKind);
            $missed = $this->memory->missed($source, $ids, $mediaKind);
            $unasked = array_values(array_filter($ids, fn (string $id): bool => ! isset($mapped[$id]) && ! isset($missed[$id])));
            $refs = $unasked === [] ? [] : $this->externalRefs->refsFor($mediaKind->value, $source, $unasked);

            if ($refs === null) {
                continue;
            }

            $found = [];
            $misses = [];

            foreach ($refs as $id => $ref) {
                if ($ref === null) {
                    $misses[] = (string) $id;
                } else {
                    $found[(string) $id] = $ref;
                    $mapped[(string) $id] = true;
                }
            }

            $this->memory->rememberAll($source, $mediaKind, $found);
            $this->memory->rememberMisses($source, $misses, $mediaKind);

            // A later source is asked only about the items this one did not name.
            $open = array_filter($open, fn (array $bag): bool => ! isset($bag[$source->value], $mapped[$bag[$source->value]]));
        }
    }

    /**
     * Two roads down to one episode, exact one first.
     *
     * Media servers hand out the ids of the episode *file*, and an episode's
     * tmdb or tvdb number has nothing to do with its show's — reading one as
     * the other is how integrations end up marking a stranger's series as
     * watched. So the episode's own id is only ever asked about as an
     * episode, and the descent by season and number only ever starts from ids
     * the sender explicitly called the show's.
     *
     * @param  array<string, string>  $ids
     * @param  array<string, string>  $seriesIds
     */
    private function resolveEpisode(
        array $ids,
        array $seriesIds,
        ?int $season,
        ?int $episode,
        string $locale,
    ): ?ResolvedMedia {
        $type = MediaKind::Episode->value;
        $definition = $this->types->has($type) ? $this->types->get($type) : null;
        $id = $definition?->hasSourceId ? $ids[$definition->provider] ?? null : null;
        if ($definition !== null && $id !== null) {
            $stored = $this->positions->bySourceId($definition, $id);
            if ($stored !== null) {
                return new ResolvedMedia($type, $stored->provider_ref, $id);
            }
        }

        // The episode's own ids failing to be asked about still leaves the
        // road through the show; the failure only stands if that one finds
        // nothing either.
        $unreachable = null;

        try {
            $exact = $this->first($ids, MediaKind::Episode, $locale);
        } catch (ProviderException|ProviderRejected $e) {
            [$exact, $unreachable] = [null, $e];
        }

        // What an id leads to is checked, not assumed: one that leads to a
        // show would have its ref read as an episode's, which it is not.
        if ($exact !== null && $exact->type === MediaKind::Episode->value) {
            return new ResolvedMedia($type, $exact->ref, $id);
        }

        $show = $this->first($seriesIds, MediaKind::Show, $locale);
        $found = $show === null ? null : $this->hierarchy->episode($show, $season, $episode);

        if ($found === null && $unreachable !== null) {
            throw $unreachable;
        }

        // The first delivery can precede the show's first local listing.
        // Keep the episode id for the lookup after that listing is saved.
        return $found === null ? null : new ResolvedMedia($type, $found->ref, $id);
    }

    /**
     * The first strategy with something to say about these ids.
     *
     * @param  array<string, string>  $ids
     */
    private function first(array $ids, MediaKind $mediaKind, string $locale): ?ResolvedMedia
    {
        $native = $this->nativeSource($mediaKind);

        // Our own provider's id, handed to us verbatim: zero HTTP, and
        // nothing to remember — the mapping is the id itself.
        if ($native !== null && isset($ids[$native])) {
            return new ResolvedMedia($mediaKind->value, $ids[$native]);
        }

        $unreachable = null;

        foreach ($this->sourcesFor($mediaKind) as $source) {
            try {
                $resolved = isset($ids[$source->value]) ? $this->through($source, $ids[$source->value], $mediaKind, $locale) : null;
            } catch (ProviderException|ProviderRejected $e) {
                [$resolved, $unreachable] = [null, $e];
            }

            if ($resolved !== null) {
                return $resolved;
            }
        }

        // "Nothing knows these ids" and "nobody could be asked" are different
        // answers: a scrobble retries the second, an import reports it.
        if ($unreachable !== null) {
            throw $unreachable;
        }

        return null;
    }

    /**
     * The foreign catalogs asked about for this kind, most certain first:
     * whatever its provider translates, in the provider's own order, and an
     * ISBN for a book.
     *
     * @return list<ExternalIdSource>
     */
    private function sourcesFor(MediaKind $mediaKind): array
    {
        $sources = $this->externalRefs->sourcesFor($mediaKind->value);

        return $mediaKind === MediaKind::Book ? [...$sources, ExternalIdSource::Isbn] : $sources;
    }

    /**
     * The ids worth asking about: not blank, and — since an id goes into a
     * provider's address — shaped like a ref (an ISBN excepted: it is asked
     * about as a variable of a query, never as part of a path, so it keeps
     * its own spelling).
     *
     * @param  array<string, string>  $ids
     * @return array<string, string>
     */
    private function usable(array $ids): array
    {
        return array_filter(
            $ids,
            fn (string $id, string $source): bool => trim($id) !== '' && ($source === ExternalIdSource::Isbn->value || MediaRef::holds($id)),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * One foreign id, asked about only when nothing is known of it yet
     * (ExternalIdMemory).
     */
    private function through(ExternalIdSource $source, string $id, MediaKind $mediaKind, string $locale): ?ResolvedMedia
    {
        $mapped = $this->memory->find($source, $id, $mediaKind);

        if ($mapped !== null) {
            return $mapped;
        }

        if ($this->memory->isMiss($source, $id, $mediaKind)) {
            return null;
        }

        // A provider that could not be asked (ProviderException,
        // ProviderRejected) is not a miss: it goes up unremembered, and the
        // caller decides — a scrobble retries, an import loses the entry.
        try {
            $resolved = $source === ExternalIdSource::Isbn ? $this->viaIsbn($id, $mediaKind, $locale) : $this->viaProvider($source, $id, $mediaKind);
        } catch (ItemNotFoundException) {
            // The provider answered: it has no such thing. A miss like any other.
            $resolved = null;
        }

        if ($resolved === null) {
            $this->memory->rememberMiss($source, $id, $mediaKind);

            return null;
        }

        $this->memory->remember($source, $id, $mediaKind, $resolved);

        return $resolved;
    }

    /**
     * Which id source already speaks our namespace for this kind: the
     * provider serving the type of that name, when this instance serves it.
     * A root type's ref is its provider's bare id — tmdb for films, igdb for
     * games, mal for manga — so the id is the answer.
     *
     * Not below a root: our episode ref is show:season:number, and an
     * episode's bare tmdb id is none of those three.
     */
    private function nativeSource(MediaKind $mediaKind): ?string
    {
        if (! $this->types->has($mediaKind->value)) {
            return null;
        }

        return $this->types->get($mediaKind->value)->ownCatalog();
    }

    /**
     * A foreign catalog's id, translated by whichever of our providers
     * speaks that catalog for the type of the kind's name — one id can only
     * be one thing. The foreign catalogs number episodes in their own
     * right, and so does the index asked: an episode id answers as an
     * episode. A type whose provider speaks no foreign catalog is never
     * asked.
     */
    private function viaProvider(ExternalIdSource $source, string $id, MediaKind $mediaKind): ?ResolvedMedia
    {
        $type = $mediaKind->value;

        if (! $this->types->has($type) || ! in_array($source, $this->externalRefs->sourcesFor($type), true)) {
            return null;
        }

        $ref = $this->externalRefs->refFor($type, $source, $id);

        return $ref === null ? null : new ResolvedMedia($type, $ref);
    }

    private function viaIsbn(string $isbn, MediaKind $mediaKind, string $locale): ?ResolvedMedia
    {
        if ($mediaKind !== MediaKind::Book || ! $this->types->has($mediaKind->value)) {
            return null;
        }

        $provider = $this->providers->firstSupporting(SupportsIsbnLookup::class);

        if ($provider === null) {
            return null;
        }

        // The provider speaks ISBN-13; an ISBN-10 is the same book in the older spelling.
        $thirteen = Isbn::thirteen($isbn);

        if ($thirteen === null) {
            return null;
        }

        $book = $provider->bookByIsbns([$thirteen], $locale);

        return $book === null ? null : new ResolvedMedia($book->type, $book->ref);
    }
}
