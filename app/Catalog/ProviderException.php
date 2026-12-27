<?php

namespace App\Catalog;

use App\Support\ServiceUnavailable;

/**
 * Metadata provider failure (network, upstream error, invalid response).
 */
class ProviderException extends ServiceUnavailable
{
    /** An entry the service always names by id came without one: not an answer we can read. */
    public static function missingId(string $service): self
    {
        return new self('catalog.entry_without_id', ['service' => $service]);
    }

    /** An answer that came without what every answer to $path holds. */
    public static function unusableAnswer(string $service, string $path): self
    {
        return new self('catalog.answer_without_data', ['service' => $service, 'path' => $path]);
    }
}
