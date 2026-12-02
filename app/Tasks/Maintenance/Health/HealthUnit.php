<?php

namespace App\Tasks\Maintenance\Health;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** What a number in the weekly report counts, so the page writes it: a size, a count, a length of time. */
#[TypeScript]
enum HealthUnit: string
{
    case Bytes = 'bytes';
    case Count = 'count';
    case Minutes = 'minutes';
}
