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
 * PUT /api/v1/media/{type}/{ref}/progress.
 */
#[Name('log_progress')]
#[Description('Log progress on a book, game, manga or comic in its unit (pages, minutes, chapters, issues). A comic accepts a counter only before individual issue tracking. Prefer `mark_watched` for issues. Supply exactly one amount. Use `add` for a session or `set` for the total so far. Logging progress resumes a dropped attempt. Use `start_over` first for a new attempt from zero. Reaching the end finishes the title. On a title already finished, with nothing open, the end records nothing (a reread starts below it).')]
#[IsDestructive(false)]
final class LogProgress extends LibraryTool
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
            'add' => $schema->integer()->min(1)->nullable()->description('Amount to add for this session. Omit when using `set`.'),
            'set' => $schema->integer()->min(0)->nullable()->description('New total, including zero. Omit when using `add`.'),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        return $this->relay($this->api->call($http, 'PUT', 'media.progress.update', self::at($request), $request->only(['add', 'set'])));
    }
}
