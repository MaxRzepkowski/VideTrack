<?php

namespace App\Catalog\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A run of editorial text. Only catalog identifiers cross the boundary, never URLs or HTML. */
#[TypeScript]
final readonly class ComicTextPart
{
    public function __construct(
        public string $text,
        public ?string $comicRef = null,
        public ?string $issueId = null,
        public ?int $heading = null,
        public ?string $characterRef = null,
    ) {}
}
