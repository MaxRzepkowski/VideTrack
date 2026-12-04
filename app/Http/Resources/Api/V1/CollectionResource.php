<?php

namespace App\Http\Resources\Api\V1;

use App\Catalog\Data\CollectionDetails;
use App\Catalog\ImageUrls;
use App\Library\Data\UserMediaState;
use Illuminate\Http\Request;

/**
 * A provider collection: what it is, and its parts in the collection's order
 * (a saga by release, a series by its numbering), each a card with the
 * user's state.
 *
 * @mixin CollectionDetails
 */
class CollectionResource extends ApiResource
{
    /**
     * @param  array<string, UserMediaState>  $states  "type:ref" => state
     */
    public function __construct(private readonly CollectionDetails $collection, private readonly string $provider, private readonly array $states)
    {
        parent::__construct($collection);
    }

    /**
     * @return array{provider: string, ref: string, name: string, overview: string|null, posterUrl: string|null, backdropUrl: string|null, parts: array<array-key, mixed>}
     */
    public function toArray(Request $request): array
    {
        return [
            'provider' => $this->provider,
            'ref' => $this->collection->ref,
            'name' => $this->collection->name,
            'overview' => $this->collection->overview,
            'posterUrl' => ImageUrls::of($this->collection->posterPath, ImageUrls::POSTER),
            'backdropUrl' => ImageUrls::of($this->collection->backdropPath, ImageUrls::BACKDROP),
            'parts' => MediaSummaryResource::withStates($this->collection->parts, $this->states)->resolve($request),
        ];
    }
}
