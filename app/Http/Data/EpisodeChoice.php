<?php

namespace App\Http\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The row and its address together identify the choice across a catalog refresh. */
#[TypeScript]
final readonly class EpisodeChoice
{
    public function __construct(
        public int $id,
        public string $ref,
        public int $season,
        public int $number,
        public string $title,
    ) {}
}
