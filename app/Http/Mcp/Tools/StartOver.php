<?php

namespace App\Http\Mcp\Tools;

use App\Accounts\TokenAbility;
use App\Library\AttemptStatus;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * POST /api/v1/media/{type}/{ref}/attempts.
 */
#[Name('start_over')]
#[Description('Add a new attempt beside the history, which stays as it is: the only way to keep a drop, since anything else done to a dropped title carries the dropped attempt on, and the way to log another playthrough or reading as an entry of its own. A show or comic begins a new cycle (as `start_rewatch` does). Any other title takes the new attempt\'s `status`: in progress from zero (the default for a title that counts its progress), on hold, or closed as completed (the default for a film) or dropped at `watched_at`. One attempt is open at a time.')]
#[IsDestructive(false)]
final class StartOver extends LibraryTool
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
            'status' => $schema->string()->enum(array_column(AttemptStatus::cases(), 'value'))->description('Omit for shows, seasons and comics. "in_progress" only for a title that counts its progress.'),
            'watched_at' => $schema->string()->description('A completed or dropped attempt, when: "now", "release" (the day it came out), "unknown" (the user does not remember), a day (YYYY-MM-DD) or a time (YYYY-MM-DDTHH:MM) on the user\'s clock, or a time with its offset, not in the future. Now when left out.'),
            'amount' => $schema->integer()->min(1)->description('A completed or dropped attempt, what it took in the type\'s unit (a game: minutes played).'),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        return $this->relay($this->api->call($http, 'POST', 'media.attempts.store', self::at($request), $request->only(['status', 'watched_at', 'amount'])));
    }
}
