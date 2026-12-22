<?php

namespace App\Http\Resources\Api\V1;

use App\Catalog\Data\KeywordData;
use App\Catalog\Data\MediaDetails;
use App\Catalog\Data\MediaSummary;
use App\Catalog\Data\TitleCredits;
use App\Library\Data\UserMediaState;
use Illuminate\Http\Request;

/**
 * The full detail payload, minus what only a rendered page needs (images
 * beyond the poster, videos, recommendations), with the user's state on the
 * position, on each of its children and on the cards a provider keeps in
 * `extra` (a show's last and next episode). Type-specific fields stay in
 * `extra`, exactly as the provider layer delivers them — the core does not
 * know what a game's or a book's extras mean. `ids` names the title in every
 * catalog known for it, its own first.
 *
 * @mixin MediaDetails
 */
class MediaDetailsResource extends ApiResource
{
    /**
     * @param  array<string, UserMediaState>  $states  the library's "type:ref" map, every card of the details in it
     * @param  array<string, string>  $ids  catalog => id
     * @param  TitleCredits|null  $credits  the head of its credits, where the reader asked for them
     */
    public function __construct(MediaDetails $details, private readonly array $states, private readonly array $ids, private readonly ?TitleCredits $credits = null)
    {
        parent::__construct($details);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...(new MediaSummaryResource($this->summary))->toArray($request),
            'tagline' => $this->tagline,
            'overview' => $this->overview,
            'runtime' => $this->runtime,
            'genres' => $this->genres,
            'status' => $this->status?->value,
            'originalLanguage' => $this->originalLanguage,
            'certification' => $this->certification,
            'keywords' => array_map(fn (KeywordData $keyword): string => $keyword->name, $this->keywords),
            'ids' => $this->ids,
            'externalLinks' => $this->externalLinks,
            'extra' => $this->extraWithStates($request),
            'children' => MediaSummaryResource::withStates($this->children, $this->states),
            'state' => $this->states[$this->summary->key()],
            ...($this->credits === null ? [] : ['credits' => (new TitleCreditsResource($this->credits))->resolve($request)]),
        ];
    }

    /**
     * The extras, each card in them (alone or in a list) with the user's state.
     *
     * @return array<string, mixed>
     */
    private function extraWithStates(Request $request): array
    {
        $card = fn (mixed $value): mixed => $value instanceof MediaSummary
            ? MediaSummaryResource::withState($value, $this->states)->resolve($request)
            : $value;

        return array_map(fn (mixed $value): mixed => is_array($value) ? array_map($card, $value) : $card($value), $this->wireExtra());
    }
}
