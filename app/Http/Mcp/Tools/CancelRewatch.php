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
#[Description('Cancel the newest cycle of a show or comic. Deletes that cycle and restores the previous one.')]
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
            'cycle' => $schema->integer()->min(WatchCycle::FIRST_REWATCH)->description('The `cycle` of the current state as last seen (from `get_title` or the answer that started the rewatch). Given, a cancel repeated or sent after another one is refused instead of canceling the run before.'),
            'cycle_id' => $this->cycleId($schema),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        return $this->relay($this->api->call($http, 'DELETE', 'media.cycles.destroy', self::at($request), $request->only(['cycle', 'cycle_id'])));
    }
}
