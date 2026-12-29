<?php

namespace App\Catalog\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
final readonly class CharacterPortrait
{
    public function __construct(
        public ?string $url,
        public ?int $appearances,
    ) {}
}
