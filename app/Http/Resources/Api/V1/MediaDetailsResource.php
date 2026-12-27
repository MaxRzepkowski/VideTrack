<?php

namespace App\Http\Resources\Api\V1;

use App\Catalog\Data\KeywordData;
use App\Catalog\Data\MediaDetails;
use App\Catalog\Data\MediaSummary;
use App\Catalog\Data\TitleCredits;
use App\Catalog\PublicShapes;
use App\Catalog\TitleStatus;
use App\Library\Data\UserMediaState;
use App\Support\JsonMap;
use Illuminate\Http\Request;
use stdClass;

/**
 * The full detail payload, minus what only a rendered page needs (images
 * beyond the poster, videos, recommendations), with the user's state on the
 * position, on each of its children and on the cards a provider keeps in
 * `extra` (a show's last and next episode). Type-specific fields stay in
 * `extra`, exactly as the provider layer delivers them — the core does not
 * know what a game's or a book's extras mean. `ids` names the title in every
 * catalog known for it, its own first.
 *
 * @phpstan-import-type PublicFields from PublicShapes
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
     * @return PublicFields&array{
     *     tagline: string|null,
     *     overview: string|null,
     *     runtime: int|null,
     *     genres: list<string>,
     *     status: value-of<TitleStatus>|null,
     *     originalLanguage: string|null,
     *     certification: string|null,
     *     keywords: list<string>,
     *     ids: array<string, string>,
     *     externalLinks: array<string, string>|stdClass,
     *     extra: array<string, mixed>|stdClass,
     *     children: list<MediaSummaryResource>,
     *     state: UserMediaState,
     *     credits?: TitleCreditsResource,
     *     ...
     * }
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
            'externalLinks' => JsonMap::of($this->externalLinks),
            'extra' => JsonMap::of($this->extraWithStates()),
            'children' => MediaSummaryResource::cards($this->children, $this->states),
            'state' => $this->states[$this->summary->key()],
            ...($this->credits === null ? [] : ['credits' => new TitleCreditsResource($this->credits)]),
        ];
    }

    /**
     * The extras, each card in them (alone or in a list) with the user's state.
     *
     * @return array<string, mixed>
     */
    private function extraWithStates(): array
    {
        $card = fn (mixed $value): mixed => $value instanceof MediaSummary
            ? MediaSummaryResource::withState($value, $this->states)
            : $value;

        return array_map(fn (mixed $value): mixed => is_array($value) ? array_map($card, $value) : $card($value), $this->wireExtra());
    }
}
