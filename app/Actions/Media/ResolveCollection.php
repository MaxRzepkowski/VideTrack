<?php

namespace App\Actions\Media;

use App\Catalog\Contracts\SupportsCollections;
use App\Catalog\Creators\CreatorKind;
use App\Catalog\Creators\CreatorRef;
use App\Catalog\Creators\UnknownCreator;
use App\Catalog\Data\CollectionDetails;
use App\Catalog\ProviderRegistry;
use App\Support\ExternalServiceException;

/**
 * A provider collection (a film saga, a game or book series) as its provider
 * curates it, its parts in the collection's order. Nothing is stored.
 */
final readonly class ResolveCollection
{
    public function __construct(private ProviderRegistry $providers) {}

    /**
     * @throws UnknownCreator|ExternalServiceException
     */
    public function execute(string $providerCode, string $ref, string $locale): CollectionDetails
    {
        $provider = $this->providers->find($providerCode);

        if (! $provider instanceof SupportsCollections) {
            throw UnknownCreator::of(new CreatorRef(CreatorKind::Collection, $providerCode, $ref));
        }

        return $provider->collection($ref, $locale);
    }
}
