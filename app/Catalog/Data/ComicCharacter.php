<?php

namespace App\Catalog\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
final readonly class ComicCharacter
{
    /**
     * @param  list<string>  $aliases
     * @param  list<string>  $creators
     * @param  list<string>  $powers
     * @param  array<string, list<ComicTextPart>>  $sections
     * @param  array<string, string>  $illustrations
     * @param  list<string>  $photos
     * @param  list<IssueCredit>  $series
     * @param  list<IssueCredit>  $appearances
     * @param  list<IssueCredit>  $friends
     * @param  list<IssueCredit>  $enemies
     * @param  list<string>  $teams
     * @param  list<string>  $movies
     * @param  list<string>  $arcs
     * @param  array<string, string>  $externalLinks
     */
    public function __construct(
        public string $ref,
        public string $name,
        public ?string $realName,
        public ?string $portrait,
        public ?string $summary,
        public ?string $publisher,
        public ?string $origin,
        public ?string $birth,
        public array $aliases,
        public array $creators,
        public array $powers,
        public array $sections,
        public array $illustrations,
        public array $photos,
        public ?IssueCredit $debut,
        public array $series,
        public array $appearances,
        public int $page,
        public int $pages,
        public int $total,
        public array $friends,
        public array $enemies,
        public array $teams,
        public array $movies,
        public array $arcs,
        public array $externalLinks,
    ) {}
}
