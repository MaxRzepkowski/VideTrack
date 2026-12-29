<?php

namespace App\Catalog\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
final readonly class IssueCredits
{
    /**
     * @param  array<string, list<IssueCredit>>  $roles
     * @param  list<IssueCredit>  $characters
     * @param  list<IssueCredit>  $arcs
     * @param  list<IssueCredit>  $teams
     * @param  list<IssueCredit>  $locations
     * @param  list<IssueCredit>  $objects
     * @param  list<IssueCredit>  $concepts
     */
    public function __construct(
        public string $issueNumber,
        public ?string $coverDate,
        public ?string $saleDate,
        public array $roles,
        public array $characters,
        public array $arcs,
        public array $teams,
        public array $locations,
        public array $objects,
        public array $concepts,
    ) {}
}
