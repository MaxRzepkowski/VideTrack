<?php

namespace App\Http\Mcp\Tools;

use App\Accounts\TokenAbility;
use App\Enums\PositionStatus;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * PUT /api/v1/media/{type}/{ref}/status.
 */
#[Name('set_status')]
#[Description('Change the current attempt. On a film or a title with a progress counter, dropping a completed attempt changes that entry in place. Dropping a show or comic keeps its history. Dropping an episode or issue skips it. Use `on_hold` to pause, `in_progress` for a title with a counter, or `start_over` for a separate attempt. Clearing a status resumes where the user left off unless `discard_progress` is set. Check the resulting state before clearing again, as a second clear may remove a different status.')]
final class SetStatus extends LibraryTool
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
            'status' => $schema->string()->enum([PositionStatus::Dropped->value, PositionStatus::OnHold->value, PositionStatus::InProgress->value, self::CLEARED])->description('"none" clears the status.')->required(),
            'play_id' => $schema->integer()->min(1)->description('Required to change a completion to dropped, on hold or in progress. Use the latest completion id from `get_history`. Omit for an open attempt.'),
            'dropped_at' => $schema->string()->description('When it was dropped: "now", "release", "unknown" (the user does not remember), a day (YYYY-MM-DD) or a time (YYYY-MM-DDTHH:MM) on the user\'s clock, or a time with its offset, not in the future. Now when left out.'),
            'discard_progress' => $schema->boolean()->description('With "none": throw away what was logged of the paused attempt.'),
            'cycle' => $schema->integer()->min(1)->description('Only with "none" and discard_progress true. The cycle the user confirmed, initially 1.'),
            'cycle_id' => $this->cycleId($schema),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        $status = $request->string('status')->toString();

        return $this->relay($this->api->call($http, 'PUT', 'media.status.update', self::at($request), [
            'status' => $status === self::CLEARED ? null : $status,
            ...$request->only(['play_id', 'dropped_at', 'discard_progress', 'cycle', 'cycle_id']),
        ]));
    }
}
