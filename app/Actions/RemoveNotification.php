<?php

namespace App\Actions;

use Illuminate\Notifications\DatabaseNotification;

/** One notification taken off the user's feed. */
final readonly class RemoveNotification
{
    public function execute(DatabaseNotification $notification): void
    {
        $notification->delete();
    }
}
