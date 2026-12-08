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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

/**
 * PUT /api/v1/media/{type}/{ref}/status.
 */
#[Name('set_status')]
#[Description('Change the status of the current attempt: dropped (with when), on hold, in progress (a title that counts its progress), or clear the status: clearing resumes where the user left off, or starts afresh with `discard_progress`. Any status on a dropped title removes the drop from the history, and on a completed one turns the completion into a drop or, on hold or in progress, takes it out of the history; `start_over` keeps both beside a new attempt.')]
#[IsIdempotent]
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
            'dropped_at' => $schema->string()->description('When it was dropped: "now", "release", a day (YYYY-MM-DD) or a time (YYYY-MM-DDTHH:MM) on the user\'s clock, or a time with its offset, not in the future. Now when left out.'),
            'discard_progress' => $schema->boolean()->description('With "none": throw away what was logged of the paused attempt.'),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        $status = $request->string('status')->toString();

        return $this->relay($this->api->call($http, 'PUT', 'media.status.update', self::at($request), [
            'status' => $status === self::CLEARED ? null : $status,
            ...$request->only(['dropped_at', 'discard_progress']),
        ]));
    }
}
