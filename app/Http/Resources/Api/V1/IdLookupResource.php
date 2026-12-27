<?php

namespace App\Http\Resources\Api\V1;

use App\Catalog\Data\IdLookup;
use App\Library\Data\UserMediaState;
use App\Support\JsonMap;
use Illuminate\Http\Request;
use stdClass;

/**
 * One title asked for by an id: what was asked, the card found under it with
 * the user's state, and every id it goes by; or none.
 *
 * @mixin IdLookup
 */
class IdLookupResource extends ApiResource
{
    public function __construct(private readonly IdLookup $lookup, private readonly ?UserMediaState $state = null)
    {
        parent::__construct($lookup);
    }

    /**
     * @return array{source: string, id: string, type: string, media: MediaSummaryResource|null, ids: array<string, string>|stdClass, unavailable: bool}
     */
    public function toArray(Request $request): array
    {
        return [
            'source' => $this->lookup->query->source,
            'id' => $this->lookup->query->id,
            'type' => $this->lookup->query->kind->value,
            'media' => $this->lookup->match === null ? null : new MediaSummaryResource($this->lookup->match, $this->state),
            'ids' => JsonMap::of($this->lookup->ids),
            'unavailable' => $this->lookup->unavailable,
        ];
    }
}
