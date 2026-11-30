<?php

namespace App\Integrations\Import\Rows;

/**
 * A setting by the name it is stored under, already held to the settings'
 * rules and in their stored form. It fills the setting only where the account
 * still follows the default.
 */
final readonly class PreferenceRow implements ImportRow
{
    public function __construct(
        public string $key,
        public mixed $value,
    ) {}
}
