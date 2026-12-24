<?php

namespace App\Http\Requests\Concerns;

/**
 * How an address is read by a page that never fails over it: a stale, shared
 * or hand-edited parameter that makes no sense reads as one left out.
 */
trait ReadsForgivingQuery
{
    /** The parameter's text, trimmed; null when it is blank, missing or not text at all (`?q[]=x`). */
    private function text(string $key): ?string
    {
        $value = trim((string) $this->string($key, strict: true));

        return $value === '' ? null : $value;
    }

    /** A search term, cut to the length its query reads: a pasted wall of text is shortened, not refused. */
    private function searchTerm(string $key, int $maxLength): ?string
    {
        $term = $this->text($key);

        return $term === null ? null : mb_substr($term, 0, $maxLength);
    }

    /** A calendar day written `YYYY-MM-DD`; null for any other text and for a day no month has. */
    private function day(string $key): ?string
    {
        $value = $this->text($key) ?? '';

        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            ? $value
            : null;
    }

    /** Which page of the listing is asked for; the first when it names none. */
    private function pageNumber(): int
    {
        return max(1, $this->integer('page', 1));
    }
}
