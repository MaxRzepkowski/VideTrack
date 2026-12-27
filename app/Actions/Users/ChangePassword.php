<?php

namespace App\Actions\Users;

use App\Models\User;

/**
 * A new password chosen in the settings: sessions opened with the old one end
 * (AuthenticateSession compares its hash). API tokens and connected identity
 * providers stay, unlike in {@see RecoverAccount}.
 */
final readonly class ChangePassword
{
    public function execute(User $user, string $password): void
    {
        $user->update(['password' => $password]);
    }
}
