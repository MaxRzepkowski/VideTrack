<?php

namespace App\Http\Mcp\Tools;

use App\Accounts\TokenAbility;
use App\Http\Requests\Api\V1\PageRequest;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * GET /api/v1/lists/{list}: the list with one page of what is on it.
 */
#[Name('get_list')]
#[Description('One of the user\'s lists with one page of what is on it, in its order: titles with the user\'s `state`, people and companies. `meta` says how many pages there are.')]
#[IsReadOnly]
final class GetList extends LibraryTool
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
            'list_id' => $schema->integer()->min(1)->description('The list, from `get_lists`.')->required(),
            'page' => $schema->integer()->min(1)->description('The page, from 1.'),
            'per_page' => $schema->integer()->min(1)->max(PageRequest::MAX_PER_PAGE)->description('Items per page, '.PageRequest::DEFAULT_PER_PAGE.' when left out.'),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        return $this->relay($this->api->call($http, 'GET', 'lists.show', ['list' => $request->integer('list_id')], $request->only(['page', 'per_page'])));
    }
}
