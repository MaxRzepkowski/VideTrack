<?php

namespace App\Catalog\Wikidata;

use App\Catalog\MediaKind;
use App\Support\ExternalServiceException;

/**
 * The other way round from TitleItems: what Wikidata items are called in a
 * catalogue we read. A client may name a game, a manga or a book by its
 * Wikidata item, and the catalogue serving it is not asked about Wikidata.
 */
final readonly class ItemIds
{
    /** Rows one answer may run to: an id or two per item at most, a stop for a runaway query. */
    private const MAX_ROWS = 2000;

    public function __construct(private WikidataClient $wikidata) {}

    /**
     * The first of the catalogues in which Wikidata keeps the ids of works of
     * this kind; null when it keeps none of them.
     *
     * @param  list<string>  $catalogues
     */
    public function catalogueFor(MediaKind $kind, array $catalogues): ?string
    {
        foreach ($catalogues as $catalogue) {
            if (CatalogueId::finding($kind, $catalogue) !== null) {
                return $catalogue;
            }
        }

        return null;
    }

    /**
     * Each item's id in the catalogue, all items in one question. An item
     * Wikidata keeps no such id of, or that is no item, is left out.
     *
     * @param  list<string>  $items  Wikidata item ids (Q…)
     * @return array<string, string> item => id in the catalogue
     *
     * @throws ExternalServiceException
     */
    public function in(MediaKind $kind, string $catalogue, array $items): array
    {
        $id = CatalogueId::finding($kind, $catalogue);
        $items = array_values(array_unique(array_filter($items, WikidataClient::isItem(...))));

        if ($id === null || $items === []) {
            return [];
        }

        $subjects = implode(' ', array_map(fn (string $item): string => "wd:{$item}", $items));
        $patterns = CatalogueId::patterns('item', [$id]);
        $rows = self::MAX_ROWS;
        $sparql = <<<SPARQL
            SELECT ?item ?{$id->value} WHERE {
              VALUES ?item { {$subjects} }
              {$patterns}
            }
            LIMIT {$rows}
            SPARQL;

        $found = [];

        foreach ($this->wikidata->select($sparql) as $row) {
            $item = SparqlRow::entity($row, 'item');
            $value = SparqlRow::value($row, $id->value);
            $ours = $value === null ? null : $id->ourValue($value);

            // An item with two ids of one kind (a game and its edition) is named by the first.
            if ($item !== null && $ours !== null && ! isset($found[$item])) {
                $found[$item] = $ours;
            }
        }

        return $found;
    }
}
