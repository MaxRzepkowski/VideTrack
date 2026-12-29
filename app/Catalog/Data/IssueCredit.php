<?php

namespace App\Catalog\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Identity within one issue credit group, e.g. a team or a story arc. */
#[TypeScript]
final readonly class IssueCredit
{
    public function __construct(
        public string $name,
        public ?string $ref,
        public ?string $url,
    ) {}
}
