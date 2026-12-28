<?php

namespace App\Notifications\Channels;

use App\Jobs\DeliverChannelMessage;
use App\Models\NotificationChannel;
use App\Models\User;
use App\Notifications\MediaEvent;
use App\Support\Payload;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * The user's instant channels, each handed the notification the moment it is
 * written. Delivery is queued per channel: a slow or dead one holds up
 * neither the others nor the run that found the release.
 */
final readonly class UserChannels
{
    private const HANDOVERS = 'notifications:digest-handovers';

    public function send(User $notifiable, MediaEvent $notification): void
    {
        // A release run can outlive a channel's previous mode.
        $channels = $notifiable->notificationChannels()->delivering(ChannelMode::Instant)->get(['id', 'user_id']);

        foreach ($channels as $channel) {
            DeliverChannelMessage::dispatch($channel, $notification->id ?? throw new LogicException('A media event has its id from the start.'));
        }
    }

    /**
     * The digest released entries after the switch to instant had committed.
     * The queue can recover after these entries leave the digest window.
     * Keep their ids so a retry never picks up another batch.
     *
     * @param  list<string>  $ids
     */
    public function handover(int $channelId, int $userId, array $ids): bool
    {
        try {
            DB::transaction(function () use ($channelId, $userId, $ids): void {
                $channel = NotificationChannel::query()
                    ->delivering(ChannelMode::Instant)
                    ->where('user_id', $userId)
                    ->find($channelId);

                if ($channel !== null) {
                    $this->sendPending($channel, $ids);
                }
            });

            return true;
        } catch (Throwable $e) {
            report($e);
            $pending = Payload::map(Cache::get(self::HANDOVERS));

            $batch = ['owner' => $userId, 'ids' => $ids];
            if (($pending[$channelId] ?? null) !== $batch) {
                $pending[$channelId] = $batch;
                Cache::put(self::HANDOVERS, $pending, now()->addDays(DailyDigests::MAX_WINDOW_DAYS));
            }

            return false;
        }
    }

    /** Only the digest task writes this list, one run at a time. Returns the failure count. */
    public function resumeHandovers(): int
    {
        $pending = Payload::map(Cache::get(self::HANDOVERS));
        $remaining = [];

        foreach ($pending as $channelId => $entry) {
            $batch = Payload::map($entry);
            $userId = Payload::int($batch, 'owner');
            $ids = Payload::strings($batch['ids'] ?? null);

            if (is_int($channelId) && $userId !== null && $ids !== [] && ! $this->handover($channelId, $userId, $ids)) {
                $remaining[$channelId] = $batch;
            }
        }

        if ($remaining !== $pending) {
            $remaining === []
                ? Cache::forget(self::HANDOVERS)
                : Cache::put(self::HANDOVERS, $remaining, now()->addDays(DailyDigests::MAX_WINDOW_DAYS));
        }

        return count($remaining);
    }

    /**
     * Send what was waiting for this channel's digest when it switched to instant.
     *
     * @param  list<string>|null  $ids  the unsent part of an interrupted digest, or null for a new switch
     */
    public function sendPending(NotificationChannel $channel, ?array $ids = null): void
    {
        $user = $channel->user;
        $entries = $user->notifications()->where('type', MediaEvent::class);

        if ($ids === null) {
            $entries->where('created_at', '>=', DailyDigests::windowStart($channel));
        } else {
            $entries->whereRaw('id IN (SELECT value FROM json_each(?))', [json_encode($ids, JSON_THROW_ON_ERROR)]);
        }

        $pending = $entries->whereNotIn('id', DB::table('notification_channel_deliveries')
            ->select('notification_id')
            ->where('notification_channel_id', $channel->id))
            ->reorder()->oldest()->orderBy('id')->get(['id']);

        foreach ($pending as $notification) {
            DeliverChannelMessage::dispatch($channel, $notification->id);
        }
    }
}
