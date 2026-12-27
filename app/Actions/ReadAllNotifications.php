<?php

namespace App\Actions;

use App\Models\User;

/** Everything unread in the user's feed read at once. */
final readonly class ReadAllNotifications
{
    public function execute(User $user): void
    {
        $user->unreadNotifications()->update(['read_at' => now()]);
    }
}
