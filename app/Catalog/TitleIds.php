<?php

namespace App\Catalog;

/**
 * Every id a title goes by, keyed by catalogue: its own catalogue's, which is
 * its ref (a title at the top of its hierarchy only), and the ones its
 * provider gave for the other catalogues.
 */
final readonly class TitleIds
{
    public function __construct(private MediaTypeRegistry $types) {}

    /**
     * @return array<string, string> catalogue => id
     */
    public function of(string $type, string $ref, ItemMetadata $metadata): array
    {
        $own = $this->types->get($type)->ownCatalogue();
        $tvdb = $metadata->tvdbId();

        return array_filter([
            ...($own === null ? [] : [$own => $ref]),
            ExternalIdSource::Imdb->value => $metadata->imdbId(),
            ExternalIdSource::Tvdb->value => $tvdb === null ? null : (string) $tvdb,
            ExternalIdSource::Goodreads->value => $metadata->goodreadsId(),
            ExternalIdSource::Isbn->value => $metadata->isbn(),
            ExternalIdSource::Wikidata->value => $metadata->wikidataId,
        ], fn (?string $id): bool => $id !== null);
    }
}
