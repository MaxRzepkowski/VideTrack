<?php

namespace App\Http\Mcp\Tools;

use App\Accounts\TokenAbility;
use App\Models\WatchCycle;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * DELETE /api/v1/media/{type}/{ref}/cycles.
 */
#[Name('cancel_rewatch')]
#[Description('Cancel the newest rewatch of a show: what it collected is deleted and the run before it stands as it was.')]
#[IsDestructive]
final class CancelRewatch extends LibraryTool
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
            'cycle' => $schema->integer()->min(WatchCycle::FIRST_REWATCH)->description('The `cycle` of the show\'s state as last seen (from `get_title` or the answer that started the rewatch). Given, a cancel repeated or sent after another one is refused instead of cancelling the run before.'),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        return $this->relay($this->api->call($http, 'DELETE', 'media.cycles.destroy', self::at($request), $request->only(['cycle'])));
    }
}
