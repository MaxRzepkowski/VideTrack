<?php

namespace App\Catalog;

use App\Catalog\Contracts\SupportsBulkExternalIdLookup;
use App\Catalog\Contracts\SupportsExternalIdLookup;
use App\Catalog\Wikidata\ItemIds;

/**
 * Translates a foreign catalogue's id (imdb, tvdb…) into the ref used by
 * the provider serving a media type. Sources that key their items by a
 * different catalogue than ours — a Trakt export, an incoming webhook —
 * would otherwise lose every entry whose bag of ids happens to miss ours.
 *
 * A Wikidata item is translated by the provider where it speaks Wikidata,
 * else through Wikidata itself: the item's id in a catalogue the type's
 * provider is named by or translates (a game's IGDB number, a book's
 * Goodreads id).
 *
 * Answers are memoized for the life of the instance, misses included, so a
 * single import asks about a given id exactly once. Resolve one instance
 * per run (the container hands out a fresh one) and keep it around.
 */
final class ExternalRefLookup
{
    /** @var array<string, string|null> */
    private array $memo = [];

    public function __construct(
        private readonly MediaTypeRegistry $types,
        private readonly ProviderRegistry $providers,
        private readonly ItemIds $wikidata,
    ) {}

    /**
     * The sources the provider behind $type can translate from, best first,
     * then Wikidata where Wikidata itself can name the type's titles. Empty
     * when the type is unknown here or nothing translates for it.
     *
     * @return list<ExternalIdSource>
     */
    public function sourcesFor(string $type): array
    {
        $sources = $this->providerSources($type);

        return $this->throughWikidata($type, ExternalIdSource::Wikidata) ? [...$sources, ExternalIdSource::Wikidata] : $sources;
    }

    /**
     * The provider's own ref for a foreign id, or null when it knows
     * nothing about it. A provider outage throws ProviderException and is
     * not memoized: "unknown" and "could not ask" are different answers,
     * and each caller decides what an outage costs it.
     */
    public function refFor(string $type, ExternalIdSource $source, string $id): ?string
    {
        $key = "{$type}:{$source->value}:{$id}";

        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        if ($this->throughWikidata($type, $source)) {
            return $this->memo[$key] = $this->viaWikidata($type, [$id])[$id] ?? null;
        }

        $provider = $this->lookupFor($type);

        if ($provider === null) {
            return $this->memo[$key] = null;
        }

        return $this->memo[$key] = $provider->refForExternalId($type, $source, $id);
    }

    /**
     * The provider's own refs for many foreign ids at once, where its
     * provider can be asked about them together: id => ref, or null for an
     * id it knows nothing about. Null instead when it can only be asked one
     * id at a time, which refFor() does.
     *
     * @param  list<string>  $ids
     * @return array<array-key, string|null>|null
     */
    public function refsFor(string $type, ExternalIdSource $source, array $ids): ?array
    {
        $provider = $this->lookupFor($type);
        $wikidata = $this->throughWikidata($type, $source);

        if (! $wikidata && ! $provider instanceof SupportsBulkExternalIdLookup) {
            return null;
        }

        $refs = [];
        $asked = [];

        foreach ($ids as $id) {
            $key = "{$type}:{$source->value}:{$id}";

            if (array_key_exists($key, $this->memo)) {
                $refs[$id] = $this->memo[$key];
            } else {
                $asked[] = $id;
            }
        }

        $found = match (true) {
            $asked === [] => [],
            $wikidata => $this->viaWikidata($type, $asked),
            default => $provider->refsForExternalIds($type, $source, $asked),
        };

        foreach ($asked as $id) {
            $refs[$id] = $this->memo["{$type}:{$source->value}:{$id}"] = $found[$id] ?? null;
        }

        return $refs;
    }

    /**
     * Whether Wikidata itself is asked: the id is a Wikidata item, the type's
     * provider does not speak Wikidata, and Wikidata keeps an id the
     * provider can be reached by.
     */
    private function throughWikidata(string $type, ExternalIdSource $source): bool
    {
        return $source === ExternalIdSource::Wikidata
            && ! in_array($source, $this->providerSources($type), true)
            && $this->wikidataCatalogue($type) !== null;
    }

    /**
     * The catalogue Wikidata names the type's titles in: the one the type's
     * refs belong to, else one its provider translates from. Null where
     * Wikidata cannot be the way between the type's titles and its items.
     */
    public function wikidataCatalogue(string $type): ?string
    {
        $kind = MediaKind::tryFrom($type);
        $own = $this->types->has($type) ? $this->types->get($type)->ownCatalogue() : null;

        if ($kind === null || $own === null) {
            return null;
        }

        return $this->wikidata->catalogueFor($kind, [$own, ...array_map(fn (ExternalIdSource $source): string => $source->value, $this->providerSources($type))]);
    }

    /**
     * Wikidata items translated to the type's refs: the item's id in the
     * type's own catalogue is the ref; an id in a catalogue the provider
     * translates (a book's Goodreads id) takes the provider one more step.
     *
     * @param  list<string>  $items
     * @return array<string, string> item => ref
     */
    private function viaWikidata(string $type, array $items): array
    {
        $catalogue = $this->wikidataCatalogue($type);

        if ($catalogue === null) {
            return [];
        }

        $ids = $this->wikidata->in(MediaKind::from($type), $catalogue, $items);

        if ($catalogue === $this->types->get($type)->ownCatalogue()) {
            return $ids;
        }

        // The provider's catalogues worth a second step are those it answers about many at once;
        // one asked an id at a time is not asked here.
        $refs = $this->refsFor($type, ExternalIdSource::from($catalogue), array_values(array_unique($ids))) ?? [];

        return array_filter(array_map(fn (string $id): ?string => $refs[$id] ?? null, $ids), fn (?string $ref): bool => $ref !== null);
    }

    /**
     * What the provider behind the type translates from itself.
     *
     * @return list<ExternalIdSource>
     */
    private function providerSources(string $type): array
    {
        return $this->lookupFor($type)?->externalIdSources() ?? [];
    }

    private function lookupFor(string $type): ?SupportsExternalIdLookup
    {
        if (! $this->types->has($type)) {
            return null;
        }

        $provider = $this->providers->forType($this->types->get($type));

        return $provider instanceof SupportsExternalIdLookup ? $provider : null;
    }
}
