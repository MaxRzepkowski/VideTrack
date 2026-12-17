<?php

namespace App\Actions\Users;

use App\Models\PushSubscription;
use App\Models\User;

/**
 * The browser the user signs out of no longer gets their notifications, even
 * when it could not drop its subscription itself: the next person at a
 * shared computer sees none of them.
 */
final readonly class ForgetSignedOutBrowser
{
    public function __construct(private UnsubscribeDevice $unsubscribe) {}

    public function execute(User $user, string $endpoint): void
    {
        $device = PushSubscription::query()->ofEndpoint($endpoint)->ofUser($user)->first();

        if ($device !== null) {
            $this->unsubscribe->execute($device);
        }
    }
}
