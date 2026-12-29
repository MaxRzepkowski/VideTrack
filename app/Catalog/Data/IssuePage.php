<?php

namespace App\Catalog\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
final readonly class IssuePage
{
    /** @param list<MediaSummary> $cards */
    public function __construct(
        public array $cards,
        public int $page,
        public int $pages,
        public ?string $selected,
        public bool $missing,
    ) {}
}
