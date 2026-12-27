<?php

namespace App\Actions;

use App\Models\User;

/** The user's feed emptied, read or not. */
final readonly class ClearNotifications
{
    public function execute(User $user): void
    {
        $user->notifications()->delete();
    }
}
