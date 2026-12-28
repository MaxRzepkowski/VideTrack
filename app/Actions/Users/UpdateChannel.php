<?php

namespace App\Actions\Users;

use App\Models\NotificationChannel;
use App\Notifications\Channels\ChannelMode;
use App\Notifications\Channels\Data\ChannelKind;
use App\Notifications\Channels\Data\ChannelSettings;
use App\Notifications\Channels\UserChannels;
use Illuminate\Support\Facades\DB;

/**
 * A channel's name, mode, switch or address changed; what was not sent stays
 * as saved. A name left empty goes back to the kind's, and a new address
 * replaces the old one whole and forgets how it failed.
 */
final readonly class UpdateChannel
{
    public function __construct(private UserChannels $channels) {}

    /**
     * @param  ChannelKind|null  $kind  null while the instance cannot list it: an emptied name then stays as it was
     */
    public function execute(NotificationChannel $channel, ?ChannelKind $kind, ChannelSettings $settings): void
    {
        DB::transaction(function () use ($channel, $kind, $settings): void {
            $current = NotificationChannel::query()->where('user_id', $channel->user_id)->findOrFail($channel->id);

            if ($settings->label !== null) {
                $current->label = $settings->label === '' ? $kind->label ?? $current->label : $settings->label;
            }

            $current->mode = $settings->mode ?? $current->mode;
            $current->enabled = $settings->enabled ?? $current->enabled;

            if ($settings->config !== null && $settings->config !== $current->config) {
                $current->config = $settings->config;
                $current->last_failure = null;
            }

            $current->save();

            if ($current->wasChanged('mode') && $current->enabled && $current->mode === ChannelMode::Instant) {
                $this->channels->sendPending($current);
            }

            $channel->setRawAttributes($current->getAttributes(), true);
        });
    }
}
