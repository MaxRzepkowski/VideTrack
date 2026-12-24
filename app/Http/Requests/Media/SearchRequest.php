<?php

namespace App\Http\Requests\Media;

use App\Http\Requests\Concerns\ReadsForgivingQuery;
use Illuminate\Foundation\Http\FormRequest;

/**
 * What was typed and where to look: the search page's address, and the command
 * palette's, which reads the term alone. Both may be missing — an empty page
 * waits for typing, an unknown scope falls back to the first one offered. A
 * pasted wall of text is cut, not refused: live search reloads on every
 * keystroke and has no form to show an error on.
 */
class SearchRequest extends FormRequest
{
    use ReadsForgivingQuery;

    /** The longest term any search reads. */
    public const MAX_TERM = 200;

    public function term(): string
    {
        return $this->searchTerm('q', self::MAX_TERM) ?? '';
    }

    public function scope(): string
    {
        return $this->text('scope') ?? '';
    }
}
