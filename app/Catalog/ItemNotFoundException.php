<?php

namespace App\Catalog;

use App\Support\NotFoundAtService;

/**
 * The requested position does not exist at the provider (upstream 404).
 */
class ItemNotFoundException extends NotFoundAtService
{
    /** $service holds nothing under $ref, or $ref is not one it could hold. */
    public static function at(string $service, string $ref): self
    {
        return new self('catalog.nothing_at_ref', ['service' => $service, 'ref' => $ref]);
    }
}
