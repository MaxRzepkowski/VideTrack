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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

/** PUT /api/v1/lists/{list}/items/{item}/position. */
#[Name('move_list_item')]
#[Description('Move one item on one of the user\'s lists to a place in its order, 1 being the first; the others close up around it, and a place past the end is the end. Needs no other page of the list, where `reorder_list_items` needs every id.')]
#[IsIdempotent]
final class MoveListItem extends LibraryTool
{
    protected function ability(): TokenAbility
    {
        return TokenAbility::Write;
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'list_id' => $schema->integer()->min(1)->description('The list, from `get_lists`.')->required(),
            'item_id' => $schema->integer()->min(1)->description('The item\'s `id` from `get_list`.')->required(),
            'position' => $schema->integer()->min(1)->description('Its new place, from 1.')->required(),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        return $this->relay($this->api->call($http, 'PUT', 'lists.items.move', ['list' => $request->integer('list_id'), 'item' => $request->integer('item_id')], input: $request->only(['position'])));
    }
}
