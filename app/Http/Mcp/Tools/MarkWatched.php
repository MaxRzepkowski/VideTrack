<?php

namespace App\Http\Mcp\Tools;

use App\Accounts\TokenAbility;
use App\Library\DateWord;
use App\Support\Payload;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * POST /api/v1/media/{type}/{ref}/plays. Marking again is a rewatch, as
 * everywhere, so the tool is not idempotent.
 */
#[Name('mark_watched')]
#[Description('Mark a title or a single part as watched (played, read). A show or season marks all unwatched aired episodes unless you use `next_episode`. A comic marks all unread issues unless you use `next_issue`. For one specific issue use its own type and ref. If `meta.earlierIssues` is returned, nothing was saved. Ask whether to skip those issues before retrying. Marking an episode or issue again records a repeat. Marking a dropped title finishes the dropped attempt (`start_over` keeps the drop beside a new one). To log a show without any history from half way, mark the episode the user is at with `mark_earlier`.')]
#[IsDestructive(false)]
final class MarkWatched extends LibraryTool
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
            'watched_at' => $schema->string()->description('When: "now", "release" (the day it came out), "unknown" (the user does not remember), a day (YYYY-MM-DD) or a time (YYYY-MM-DDTHH:MM) on the user\'s clock, or a time with its offset, not in the future. Now when left out.'),
            'next_episode' => $schema->boolean()->description('On a show or a season: mark only the episode the user is at.'),
            'mark_earlier' => $schema->boolean()->description('On an episode of a show with no history yet: also mark every aired episode before it, specials left out, all dated by watched_at. With any history in the show the episode is marked alone. meta.created counts them all; states carry only the marked episode, its season and its show.'),
            ...($this->supportsIssues() ? [
                'next_issue' => $schema->boolean()->description('On a comic, send true to mark only the first unread, unskipped issue.'),
                'all_issues' => $schema->boolean()->description('On a comic, send true to read all remaining issues. Omit next_issue.'),
                'ask_earlier' => $schema->boolean()->description('On an issue, default true. Send false after the user declines to skip earlier issues, leaving them unread.'),
                'drop_earlier' => $schema->integer()->min(1)->description('Only with consent, resend the issue with the exact meta.earlierIssues count to skip. Omit ask_earlier.'),
            ] : []),
            'amount' => $schema->integer()->min(1)->description('What it took, in the type\'s unit (a game: minutes played).'),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        $at = self::at($request);
        $input = $request->only(['next_episode', 'mark_earlier', 'amount', 'next_issue', 'all_issues', 'ask_earlier', 'drop_earlier']);
        if ($this->types->isIssue($at['type']) && ! isset($input['drop_earlier'])) {
            $input['ask_earlier'] ??= true;
        }

        $answer = $this->api->call($http, 'POST', 'media.plays.store', $at, [
            'watched_at' => $request->string('watched_at', DateWord::Now->value)->toString(),
            ...$input,
        ]);

        if ($answer->status === 409) {
            $gap = Payload::positiveInt(Payload::map($answer->object()['meta'] ?? null), 'earlierIssues');
            if ($gap !== null) {
                return Response::structured(['meta' => ['earlierIssues' => $gap, 'created' => 0]]);
            }
        }

        return $this->relay($answer);
    }
}
