<?php

namespace App\Http\Mcp\Tools;

use App\Accounts\TokenAbility;
use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\TitleCredits;
use App\Http\Mcp\Compact;
use App\Http\Requests\Api\V1\ShowMediaRequest;
use App\Support\Payload;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * GET /api/v1/media/{type}/{ref}.
 */
#[Name('get_title')]
#[Description('One title or part in full, including its genres, seasons or episodes, catalog `ids`, poster, backdrop and the user\'s `state`. To find a particular issue, look up its comic with `issue_number` and use the returned ref.')]
#[IsReadOnly]
final class GetTitle extends LibraryTool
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
            ...($this->supportsIssues() ? [
                'issue_number' => $schema->string()->max(IssueEntry::MAX_NUMBER_LENGTH)->description('Printed number on a comic, e.g. "0" or "500A". Use meta.issues for matching type and ref pairs. Ask which edition if there are several.'),
            ] : []),
            'with_credits' => $schema->boolean()->description('With the head of the cast (the first '.TitleCredits::CAST_SHOWN.') and the crew that made it ('.implode(', ', array_column(TitleCredits::CREW_DEPARTMENTS, 'value')).'), each with the `provider` and `ref` `get_credits` takes. The whole cast and crew: `get_cast`.'),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        $answer = $this->api->call($http, 'GET', 'media.show', self::at($request), [
            ...$request->only(['issue_number']),
            ...($request->boolean('with_credits') ? ['include' => ShowMediaRequest::INCLUDE_CREDITS] : []),
        ]);

        return $this->relayShaped($answer, fn (mixed $title): array => Compact::title(Payload::map($title)));
    }
}
