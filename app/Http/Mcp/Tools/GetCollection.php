<?php

namespace App\Http\Mcp\Tools;

use App\Accounts\TokenAbility;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * GET /api/v1/collections/{provider}/{ref}.
 */
#[Name('get_collection')]
#[Description('The parts of a collection (a film saga, a game or book series) in its order, each with the user\'s `state`. Find a collection with `search` (type collection), or take its `ref` from a title\'s `extra.collection` in `get_title` (its `provider` is the title\'s).')]
#[IsReadOnly]
final class GetCollection extends LibraryTool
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
            'provider' => $schema->string()->description('The `provider` from the search result or the title.')->required(),
            'ref' => $schema->string()->description('The `ref` from the search result or the title.')->required(),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        return $this->relay($this->api->call($http, 'GET', 'collections.show', [
            'provider' => $request->string('provider')->toString(),
            'ref' => $request->string('ref')->toString(),
        ]));
    }
}
