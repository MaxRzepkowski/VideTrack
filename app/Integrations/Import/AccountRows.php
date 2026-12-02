<?php

namespace App\Integrations\Import;

use App\Actions\Users\BackfillPreference;
use App\Actions\Users\BackfillProfileField;
use App\Integrations\Import\Rows\PreferenceRow;
use App\Integrations\Import\Rows\ProfileRow;

/**
 * The rows a backup brings about the account rather than a title: each is
 * written through its action and counted when the account took it.
 */
final readonly class AccountRows
{
    public function __construct(
        private BackfillProfileField $profile,
        private BackfillPreference $preference,
    ) {}

    public function write(ImportRun $run, ProfileRow|PreferenceRow $row): void
    {
        $run->restoredSetting(match (true) {
            $row instanceof ProfileRow => $this->profile->execute($run->user, $row->field, $row->value),
            $row instanceof PreferenceRow => $this->preference->execute($run->user, $row->key, $row->value),
        });
    }
}
