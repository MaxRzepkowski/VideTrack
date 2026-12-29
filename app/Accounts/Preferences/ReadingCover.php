<?php

namespace App\Accounts\Preferences;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Which artwork represents the next issue on the reading shelf. */
#[TypeScript]
enum ReadingCover: string
{
    case Issue = 'issue';
    case Series = 'series';
}
