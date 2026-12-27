<?php

namespace App\Actions\Scrobble;

use App\Models\WebhookEndpoint;

/** An address removed: the media server that still sends to it is told there is nothing there. */
final readonly class RemoveWebhookEndpoint
{
    public function execute(WebhookEndpoint $endpoint): void
    {
        $endpoint->delete();
    }
}
