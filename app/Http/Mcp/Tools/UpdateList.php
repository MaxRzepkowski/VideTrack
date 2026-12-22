<?php

namespace App\Http\Mcp\Tools;

use App\Accounts\TokenAbility;
use App\Http\Requests\Api\V1\StoreListRequest;
use App\Http\Requests\Api\V1\UpdateListRequest;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

/**
 * PATCH /api/v1/lists/{list}: what the assistant leaves out stays as it is.
 */
#[Name('update_list')]
#[Description('Rename a list, describe it, or make it public or private. What is left out stays as it is.')]
#[IsIdempotent]
final class UpdateList extends LibraryTool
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
            'list_id' => $schema->integer()->min(1)->required(),
            'title' => $schema->string()->max(StoreListRequest::MAX_TITLE_LENGTH),
            'description' => $schema->string()->max(UpdateListRequest::MAX_DESCRIPTION_LENGTH),
            'is_public' => $schema->boolean(),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        return $this->relay($this->api->call($http, 'PATCH', 'lists.update', ['list' => $request->integer('list_id')], $request->only(['title', 'description', 'is_public'])));
    }
}
