<?php

namespace App\Exceptions;

use App\Models\OutgoingWebhook;

/** One account keeps a limited number of outgoing webhooks. */
final class OutgoingWebhookLimitReached extends LibraryRefusal
{
    public function __construct()
    {
        parent::__construct('At most '.OutgoingWebhook::PER_USER.' outgoing webhooks for one account.');
    }

    public function field(): string
    {
        return 'url';
    }

    public function reason(): string
    {
        return trans_choice('settings.you_can_keep_at_most_webhooks', OutgoingWebhook::PER_USER, ['count' => OutgoingWebhook::PER_USER]);
    }
}
