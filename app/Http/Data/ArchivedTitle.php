<?php

namespace App\Http\Data;

use App\Catalog\Data\MediaSummary;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
final readonly class ArchivedTitle
{
    public function __construct(
        public MediaSummary $media,
        public ?string $goneAt,
        public ?int $suggestedId = null,
    ) {}
}
