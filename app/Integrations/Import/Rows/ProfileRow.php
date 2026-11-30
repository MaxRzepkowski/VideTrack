<?php

namespace App\Integrations\Import\Rows;

use App\Accounts\ProfileField;

/**
 * A part of the profile, already held to the field's rules. It fills the
 * field only where the account still has what every account starts with.
 */
final readonly class ProfileRow implements ImportRow
{
    public function __construct(
        public ProfileField $field,
        public string|bool $value,
    ) {}
}
