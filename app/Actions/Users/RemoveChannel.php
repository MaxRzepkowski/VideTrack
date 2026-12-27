<?php

namespace App\Actions\Users;

use App\Models\NotificationChannel;

/** A channel removed: no notification goes there any more, and its address is gone with it. */
final readonly class RemoveChannel
{
    public function execute(NotificationChannel $channel): void
    {
        $channel->delete();
    }
}
