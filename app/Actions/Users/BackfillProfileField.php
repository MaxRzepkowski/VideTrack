<?php

namespace App\Actions\Users;

use App\Accounts\ProfileField;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A part of the profile brought from elsewhere (a backup), written only where
 * the account still has what every account starts with: what the user wrote
 * on this account stays.
 */
final readonly class BackfillProfileField
{
    /**
     * Answers whether the profile changed.
     *
     * @param  string|bool  $value  held to the field's rules
     */
    public function execute(User $user, ProfileField $field, string|bool $value): bool
    {
        // Read again inside the write: the user may edit the profile while their import runs.
        return DB::transaction(function () use ($user, $field, $value): bool {
            if ($field->of(User::query()->findOrFail($user->id)) !== null || ProfileField::isStart($value)) {
                return false;
            }

            $user->update([$field->value => $value]);

            return true;
        });
    }
}
