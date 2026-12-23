<?php

namespace App\Http\Data;

use App\Catalog\Data\MediaSummary;
use App\Library\Data\PaletteList;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The rows the command palette shows: the history while nothing is typed, what the term finds once something is. */
#[TypeScript]
final readonly class PaletteAnswer
{
    /**
     * @param  list<MediaSummary>  $recent
     * @param  list<MediaSummary>  $results
     * @param  list<PaletteList>  $lists
     */
    public function __construct(
        public array $recent = [],
        public array $results = [],
        public array $lists = [],
    ) {}
}
