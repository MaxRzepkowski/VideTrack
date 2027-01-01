<?php

namespace App\Http\Resources\Api\V1;

use App\Catalog\Data\MediaSummary;
use App\Library\Data\PlayEntry;
use App\Library\Data\UserMediaState;
use App\Models\Play;
use Illuminate\Http\Request;

/**
 * One entry of the history under a position: the entry as {@see PlayEntry}
 * words it, and as `media` the card of the position it sits on (an episode of
 * the show asked about, the show itself for a drop) with the user's state.
 *
 * @mixin Play
 */
class HistoryEntryResource extends ApiResource
{
    /**
     * @param  array<string, UserMediaState>  $states  the library's "type:ref" map
     */
    public function __construct(private readonly Play $play, private readonly MediaSummary $media, private readonly array $states)
    {
        parent::__construct($play);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...PlayEntry::of($this->play, $this->viewerCalendar($request))->jsonSerialize(),
            'media' => MediaSummaryResource::withState($this->media, $this->states),
        ];
    }
}
