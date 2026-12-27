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
 * GET /api/v1/media/{type}/{ref}/history: one page, asked for by number.
 */
#[Name('get_history')]
#[Description('Every time the user watched (played, read) one title, season or episode, newest first. Each entry has an id for `delete_history_entry`. To change a completion with `set_status`, use the latest entry’s id as `play_id`. On a show or a season it lists every episode under it too, each with the `media` it was logged on (the episode, named), and a drop of the show itself.')]
#[IsReadOnly]
final class GetHistory extends LibraryTool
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
            'page' => $schema->integer()->min(1)->description('The page, from 1.'),
            'per_page' => $schema->integer()->min(1)->max(PageRequest::MAX_PER_PAGE)->description('Entries per page, '.PageRequest::DEFAULT_PER_PAGE.' when left out.'),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        return $this->relay($this->api->call($http, 'GET', 'media.history.index', self::at($request), $request->only(['page', 'per_page'])));
    }
}
