<?php

namespace App\Library;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The files a list downloads as from its page. */
#[TypeScript]
enum ListFileFormat: string
{
    /** A position per line, as a reader says it. */
    case Text = 'txt';

    /** A spreadsheet (RFC 4180) with the ids another service or the API knows a position by. */
    case Csv = 'csv';

    public function contentType(): string
    {
        return match ($this) {
            self::Text => 'text/plain; charset=utf-8',
            self::Csv => 'text/csv; charset=utf-8',
        };
    }
}
