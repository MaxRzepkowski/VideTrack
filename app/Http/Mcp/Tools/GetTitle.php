<?php

namespace App\Http\Mcp\Tools;

use App\Accounts\TokenAbility;
use App\Catalog\Data\TitleCredits;
use App\Http\Mcp\Compact;
use App\Http\Requests\Api\V1\ShowMediaRequest;
use App\Support\Payload;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * GET /api/v1/media/{type}/{ref}.
 */
#[Name('get_title')]
#[Description('One title, season or episode in full: what it is about, its genres, its seasons or episodes, its `ids` in the catalogues known for it (its own, IMDb, TheTVDB, Wikidata, Goodreads, ISBN), its poster and backdrop addresses, and the user\'s `state`.')]
#[IsReadOnly]
final class GetTitle extends LibraryTool
{
    protected function ability(): TokenAbility
    {
        return TokenAbility::Read;
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->position($schema),
            'with_credits' => $schema->boolean()->description('With the head of the cast (the first '.TitleCredits::CAST_SHOWN.') and the crew that made it ('.implode(', ', array_column(TitleCredits::CREW_DEPARTMENTS, 'value')).'), each with the `provider` and `ref` `get_credits` takes. The whole cast and crew: `get_cast`.'),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        $answer = $this->api->call($http, 'GET', 'media.show', self::at($request), $request->boolean('with_credits') ? ['include' => ShowMediaRequest::INCLUDE_CREDITS] : []);

        if (! $answer->succeeded()) {
            return $this->refusal($answer);
        }

        $body = $answer->object();

        return Response::structured([...Compact::answer($body), 'data' => Compact::title(Payload::map($body['data'] ?? null))]);
    }
}
