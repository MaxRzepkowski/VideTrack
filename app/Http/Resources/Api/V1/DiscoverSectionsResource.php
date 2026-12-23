<?php

namespace App\Http\Resources\Api\V1;

use App\Catalog\Data\BrowseSections;
use App\Library\Data\UserMediaState;
use Illuminate\Http\Request;

/**
 * The discover page's sections of one type, each card with the user's state:
 * trending, popular and upcoming at the type's provider.
 *
 * @mixin BrowseSections
 */
class DiscoverSectionsResource extends ApiResource
{
    /**
     * @param  array<string, UserMediaState>  $states  the library's "type:ref" map
     */
    public function __construct(private readonly BrowseSections $sections, private readonly array $states)
    {
        parent::__construct($sections);
    }

    /**
     * @return array{trending: list<MediaSummaryResource>, popular: list<MediaSummaryResource>, upcoming: list<MediaSummaryResource>}
     */
    public function toArray(Request $request): array
    {
        return [
            'trending' => MediaSummaryResource::cards($this->sections->trending, $this->states),
            'popular' => MediaSummaryResource::cards($this->sections->popular, $this->states),
            'upcoming' => MediaSummaryResource::cards($this->sections->upcoming, $this->states),
        ];
    }
}
