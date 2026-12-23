<?php

namespace App\Http\Resources\Api\V1;

use App\Catalog\PublicShapes;
use App\Models\ListItem;
use Illuminate\Http\Request;

/**
 * One position on a list. Exactly one of `media`, `person`, `company` is
 * filled — people and companies go on custom lists alone.
 *
 * @phpstan-import-type PublicPerson from PublicShapes
 * @phpstan-import-type PublicCompany from PublicShapes
 *
 * @mixin ListItem
 */
class ListItemResource extends ApiResource
{
    /**
     * @param  MediaSummaryResource|null  $card  the title's card in its hierarchy with the user's state, for a title position
     */
    public function __construct(ListItem $item, private readonly ?MediaSummaryResource $card = null)
    {
        parent::__construct($item);
    }

    /**
     * @return array{
     *     id: int,
     *     position: int,
     *     addedAt: string|null,
     *     media: MediaSummaryResource|null,
     *     person: PublicPerson|null,
     *     company: PublicCompany|null,
     * }
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'position' => $this->position,
            'addedAt' => $this->created_at?->toIso8601String(),
            'media' => $this->card,
            'person' => $this->person === null ? null : PublicShapes::person($this->person),
            'company' => $this->company === null ? null : PublicShapes::company($this->company),
        ];
    }
}
