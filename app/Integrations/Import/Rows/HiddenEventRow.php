<?php

namespace App\Integrations\Import\Rows;

/** An event the account took off its calendar, by its coordinates at the provider. */
final readonly class HiddenEventRow implements ImportRow
{
    public function __construct(
        public string $provider,
        public string $ref,
    ) {}
}
