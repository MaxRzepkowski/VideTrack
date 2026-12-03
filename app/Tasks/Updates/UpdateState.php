<?php

namespace App\Tasks\Updates;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** What the instance can say about a newer release of itself. */
#[TypeScript]
enum UpdateState: string
{
    case UpToDate = 'up-to-date';
    case Behind = 'behind';
    /** Nothing fresh is remembered: the page that shows the version asks. */
    case Unchecked = 'unchecked';
    /** GitHub did not answer the last time it was asked. */
    case Unanswered = 'unanswered';
    /** The operator switched the check off, or the source is not on GitHub. */
    case Off = 'off';
    /** A build from source has no version number to compare. */
    case FromSource = 'from-source';
}
