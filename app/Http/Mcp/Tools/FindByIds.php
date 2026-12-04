<?php

namespace App\Http\Mcp\Tools;

use App\Accounts\TokenAbility;
use App\Catalog\MediaRef;
use App\Http\Mcp\Compact;
use App\Http\Requests\Api\V1\LookupIdsRequest;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * POST /api/v1/lookup/ids.
 */
#[Name('find_by_ids')]
#[Description('Find titles by their ids, many at once: an id in another catalogue (IMDb, TheTVDB, Wikidata…) or in the title\'s own; `source` lists the catalogues this instance reads. Each comes with its `type` and `ref`, the user\'s `state`, its poster and backdrop (`posterUrl`, `backdropUrl`) and every id the title goes by (`ids`). An id found nowhere comes back without `media`; one whose catalogue could not be asked has `unavailable`.')]
#[IsReadOnly]
final class FindByIds extends LibraryTool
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
            'ids' => $schema->array()->min(1)->max(LookupIdsRequest::MAX_IDS)->items($schema->object([
                'source' => $schema->string()->enum(LookupIdsRequest::sources($this->types))->description('The catalogue the id belongs to.')->required(),
                'id' => $schema->string()->pattern('^'.MediaRef::PATTERN.'$')->max(MediaRef::MAX_LENGTH)->description('As that catalogue writes it: tt0133093, Q83495, 9780618260300.')->required(),
                'type' => $schema->string()->enum(LookupIdsRequest::types($this->types))->description('What the title is: an IMDb id names a film or a show alike.')->required(),
            ]))->required(),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        return $this->relayShaped(
            $this->api->call($http, 'POST', 'lookup.ids', input: $request->only(['ids'])),
            Compact::lookups(...),
        );
    }
}
