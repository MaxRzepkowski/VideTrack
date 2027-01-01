<?php

namespace App\Library;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** What a request may say of a viewing's date instead of a moment. */
#[TypeScript]
enum DateWord: string
{
    case Now = 'now';

    /** The item's own release date. */
    case Release = 'release';

    /** Nobody remembers: the entry is kept without a date. */
    case Unknown = 'unknown';
}
