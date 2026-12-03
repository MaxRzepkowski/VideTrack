<?php

namespace App\Http\Resources\Api\V1;

use App\Catalog\Data\MediaSummary;
use App\Catalog\PublicShapes;
use App\Library\Data\PlayEntry;
use App\Models\Play;
use Illuminate\Http\Request;

/**
 * One entry of the history under a position: the entry as {@see PlayEntry}
 * words it, and as `media` the card of the position it sits on (an episode of
 * the show asked about, the show itself for a drop). The card carries no
 * state: a history names what was watched, the state is one call away.
 *
 * @mixin Play
 */
class HistoryEntryResource extends ApiResource
{
    public function __construct(private readonly Play $play, private readonly MediaSummary $media)
    {
        parent::__construct($play);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...PlayEntry::of($this->play)->jsonSerialize(),
            'media' => PublicShapes::card($this->media),
        ];
    }
}
