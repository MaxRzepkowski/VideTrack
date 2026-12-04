<?php

namespace App\Library;

use App\Enums\SortDirection;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The axes a list's positions sort by; `order` is the manual order, the only one to rearrange in. */
#[TypeScript]
enum ListSort: string
{
    case Order = 'order';
    case Added = 'added';
    case Rating = 'rating';
    case Community = 'community';
    case Release = 'release';
    case TotalRuntime = 'total_runtime';
    case Az = 'az';

    /** Where a fresh pick of the axis starts: the list's own order and A–Z from the top, the rest newest or highest first. */
    public function naturalDirection(): SortDirection
    {
        return $this === self::Order || $this === self::Az ? SortDirection::Asc : SortDirection::Desc;
    }
}
