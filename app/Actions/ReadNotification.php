<?php

namespace App\Actions;

use Illuminate\Notifications\DatabaseNotification;

/** A notification read; one read before keeps its first moment. */
final readonly class ReadNotification
{
    public function execute(DatabaseNotification $notification): void
    {
        $notification->markAsRead();
    }
}
