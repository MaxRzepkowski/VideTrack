<?php

namespace App\Actions\Media;

use App\Catalog\Data\IdLookup;
use App\Catalog\Data\IdQuery;
use App\Catalog\ExternalIdResolver;
use App\Catalog\ItemMetadata;
use App\Catalog\ItemNotFoundException;
use App\Catalog\MediaKind;
use App\Catalog\ProviderException;
use App\Catalog\ProviderRejected;
use App\Catalog\TitleIds;
use App\Models\User;

/**
 * Titles named by their ids in other catalogues (an IMDb list, Wikidata
 * items), each found here with every id it goes by. Ids of a kind the
 * catalogue answers about many at once are asked about together first; what
 * was learnt is remembered, so an id asked about again costs nothing.
 */
final readonly class FindTitlesByIds
{
    public function __construct(
        private ExternalIdResolver $resolver,
        private ResolveTitleDetails $details,
        private TitleIds $titleIds,
    ) {}

    /**
     * @param  list<IdQuery>  $queries
     * @return list<IdLookup> in the order asked
     */
    public function execute(User $viewer, array $queries, string $locale): array
    {
        $byKind = [];

        foreach ($queries as $query) {
            $byKind[$query->kind->value][] = [$query->source => $query->id];
        }

        foreach ($byKind as $kind => $bags) {
            try {
                $this->resolver->prefetch($bags, MediaKind::from($kind));
            } catch (ProviderException|ProviderRejected) {
                // Each id is asked about again on its own below, and says so there.
            }
        }

        return array_map(fn (IdQuery $query): IdLookup => $this->find($viewer, $query, $locale), $queries);
    }

    private function find(User $viewer, IdQuery $query, string $locale): IdLookup
    {
        try {
            $found = $this->resolver->resolve([$query->source => $query->id], $query->kind, $locale);

            if ($found === null) {
                return new IdLookup($query);
            }

            $details = $this->details->execute($viewer, $found->type, $found->ref, $locale)->details;
        } catch (ItemNotFoundException) {
            return new IdLookup($query);
        } catch (ProviderException|ProviderRejected $e) {
            report($e);

            return new IdLookup($query, unavailable: true);
        }

        // The id asked for names the title too, though its catalogue may not keep it (a game's Wikidata item).
        $ids = $this->titleIds->of($found->type, $found->ref, ItemMetadata::fromDetails($details), [$query->source => $query->id]);

        return new IdLookup($query, $details->summary, $ids);
    }
}
