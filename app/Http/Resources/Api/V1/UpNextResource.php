<?php

namespace App\Http\Resources\Api\V1;

use App\Library\Data\UpNextEntry;
use App\Library\Data\UserMediaState;
use Illuminate\Http\Request;

/**
 * One show of the "Up next" shelf: the show, the first episode the user has
 * not watched, each with the user's state, and how far along the show they
 * are. The bar's segments and the card's poster stay with the page.
 *
 * @mixin UpNextEntry
 */
class UpNextResource extends ApiResource
{
    /**
     * @param  array<string, UserMediaState>  $states  the library's "type:ref" map
     */
    public function __construct(private readonly UpNextEntry $entry, private readonly array $states)
    {
        parent::__construct($entry);
    }

    /**
     * @return array{show: MediaSummaryResource, episode: MediaSummaryResource, watchedEpisodes: int, airedEpisodes: int, remainingEpisodes: int}
     */
    public function toArray(Request $request): array
    {
        return [
            'show' => MediaSummaryResource::withState($this->entry->show, $this->states),
            'episode' => MediaSummaryResource::withState($this->entry->episode, $this->states),
            'watchedEpisodes' => $this->entry->watchedEpisodes,
            'airedEpisodes' => $this->entry->airedEpisodes,
            'remainingEpisodes' => $this->entry->remainingEpisodes,
        ];
    }
}
