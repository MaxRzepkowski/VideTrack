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
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * DELETE /api/v1/media/{type}/{ref}/plays.
 */
#[Name('unmark_watched')]
#[Description('Remove every entry in the current cycle for a title or part, including its episodes or issues and any drop. To remove one viewing only, use `delete_history_entry`.')]
#[IsDestructive]
final class UnmarkWatched extends LibraryTool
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
            ...$this->position($schema),
            'cycle' => $schema->integer()->min(1)->description('The cycle the user confirmed. A different active cycle will be left untouched. The initial cycle is 1.'),
            'cycle_id' => $this->cycleId($schema),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        return $this->relay($this->api->call($http, 'DELETE', 'media.plays.destroy', self::at($request), $request->only(['cycle', 'cycle_id'])));
    }
}
