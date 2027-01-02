<?php

namespace App\Library\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The aired episodes before one, as the offer to mark them along
 * with it names them: how many, and from which to which.
 */
#[TypeScript]
final readonly class EarlierRun
{
    public function __construct(
        public int $count,
        public EpisodePointer $first,
        public EpisodePointer $last,
    ) {}

    /** @param  list<EpisodePointer>  $episodes  in order */
    public static function of(array $episodes): ?self
    {
        return $episodes === [] ? null : new self(count($episodes), $episodes[0], $episodes[count($episodes) - 1]);
    }
}
