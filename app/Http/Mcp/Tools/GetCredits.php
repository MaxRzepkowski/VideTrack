<?php

namespace App\Http\Mcp\Tools;

use App\Accounts\TokenAbility;
use App\Catalog\CompanyRole;
use App\Catalog\Creators\CreatorKind;
use App\Catalog\Creators\CreditOrder;
use App\Catalog\Department;
use App\Catalog\MediaRef;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use LogicException;

/**
 * GET /api/v1/{people|companies|networks}/{provider}/{ref}/credits.
 */
#[Name('get_credits')]
#[Description('The titles of a person, a company or a network, each once with the user\'s `state` and what the creator did on it. They come a page at a time while `meta.hasMore` is true; `type`, `department` or `role` narrow a long list. Find the creator with `search`, or take it from a title: `get_title` names its studios, networks and creators.')]
#[IsReadOnly]
final class GetCredits extends LibraryTool
{
    /** The creators with a catalogue of their own; a collection's titles are its parts. */
    private const KINDS = [CreatorKind::Person, CreatorKind::Company, CreatorKind::Network];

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
            'kind' => $schema->string()->enum(array_map(fn (CreatorKind $kind): string => $kind->value, self::KINDS))->required(),
            'provider' => $schema->string()->description('The `provider` from the search result.')->required(),
            'ref' => $schema->string()->max(MediaRef::MAX_LENGTH)->description('The `ref` from the search result.')->required(),
            'type' => $schema->string()->enum(array_keys($this->types->all()))->description('Only titles of this media type.'),
            'department' => $schema->string()->enum(array_column(Department::cases(), 'value'))->description('A person only: titles they had this part in.'),
            'sort' => $schema->string()->enum(array_column(CreditOrder::cases(), 'value'))->description('A person only: the catalogue\'s order (left out; for films and books, the most popular first), or by release, oldest first.'),
            'role' => $schema->string()->enum(array_column(CompanyRole::cases(), 'value'))->description('A company or network only: titles it had this role on. Applied to each page, so a page may come back empty while more follow.'),
            'page' => $schema->integer()->min(1)->description('The next page; 1 when left out.'),
        ];
    }

    protected function answer(Request $request, HttpRequest $http): ResponseFactory|Response
    {
        $route = match (CreatorKind::from($request->string('kind')->toString())) {
            CreatorKind::Person => 'people.credits.index',
            CreatorKind::Company => 'companies.credits.index',
            CreatorKind::Network => 'networks.credits.index',
            CreatorKind::Collection => throw new LogicException('The schema offers no collection.'),
        };

        return $this->relay($this->api->call($http, 'GET', $route, [
            'provider' => $request->string('provider')->toString(),
            'ref' => $request->string('ref')->toString(),
        ], array_filter([
            'type' => $request->string('type')->toString(),
            'department' => $request->string('department')->toString(),
            'sort' => $request->string('sort')->toString(),
            'role' => $request->string('role')->toString(),
            'page' => $request->integer('page'),
        ])));
    }
}
