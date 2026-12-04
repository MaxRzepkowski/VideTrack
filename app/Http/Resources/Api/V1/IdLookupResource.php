<?php

namespace App\Http\Resources\Api\V1;

use App\Catalog\Data\IdLookup;
use App\Library\Data\UserMediaState;
use Illuminate\Http\Request;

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
     * @return array{source: string, id: string, type: string, media: array<array-key, mixed>|null, ids: array<string, string>, unavailable: bool}
     */
    public function toArray(Request $request): array
    {
        return [
            'source' => $this->lookup->query->source,
            'id' => $this->lookup->query->id,
            'type' => $this->lookup->query->kind->value,
            'media' => $this->lookup->match === null ? null : (new MediaSummaryResource($this->lookup->match, $this->state))->resolve($request),
            'ids' => $this->lookup->ids,
            'unavailable' => $this->lookup->unavailable,
        ];
    }
}
