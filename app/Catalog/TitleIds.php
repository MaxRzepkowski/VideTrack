<?php

namespace App\Catalog;

/**
 * Every id a title goes by, keyed by catalog: its own catalog's, which is
 * its ref (a title at the top of its hierarchy only), the ones its provider
 * gave for the other catalogs, and any id found to name it elsewhere where
 * its catalog keeps none of that source.
 */
final readonly class TitleIds
{
    public function __construct(private MediaTypeRegistry $types) {}

    /**
     * @param  array<string, string>  $alsoKnownAs  ids found to name the title elsewhere (the one it was
     *                                              asked for by), kept where its catalog keeps none of that source
     * @return array<string, string> catalog => id
     */
    public function of(string $type, string $ref, ItemMetadata $metadata, array $alsoKnownAs = []): array
    {
        $own = $this->types->get($type)->ownCatalog();
        $tvdb = $metadata->tvdbId();

        $ids = array_filter([
            ...($own === null ? [] : [$own => $ref]),
            ExternalIdSource::Imdb->value => $metadata->imdbId(),
            ExternalIdSource::Tvdb->value => $tvdb === null ? null : (string) $tvdb,
            ExternalIdSource::Goodreads->value => $metadata->goodreadsId(),
            ExternalIdSource::Isbn->value => $metadata->isbn(),
            ExternalIdSource::Wikidata->value => $metadata->wikidataId,
        ], fn (?string $id): bool => $id !== null);

        foreach ($alsoKnownAs as $source => $id) {
            // An ISBN is named in its one spelling here, as the catalog's own is.
            $id = $source === ExternalIdSource::Isbn->value ? Isbn::thirteen($id) : $id;

            if ($id !== null) {
                $ids += [$source => $id];
            }
        }

        return $ids;
    }
}
