<?php

namespace App\Integrations\Mail;

use App\Notifications\Channels\ChannelRegistry;
use App\Support\Delivery\OutgoingMail;
use Illuminate\Support\ServiceProvider;

/**
 * E-mail notifications, offered only where the instance really sends mail:
 * the `log` and `array` mailers only write it down.
 */
final class MailServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving(ChannelRegistry::class, function (ChannelRegistry $channels): void {
            if (OutgoingMail::enabled()) {
                $channels->register(MailChannel::CODE, MailChannel::class);
            }
        });
    }
}
