<?php

namespace App\Jobs;

use App\Models\NotificationChannel;
use App\Notifications\Channels\ChannelDeliveries;
use App\Notifications\Channels\ChannelMessages;
use App\Notifications\Channels\ChannelMode;
use App\Notifications\Channels\ChannelRegistry;
use App\Notifications\MediaEvent;
use App\Notifications\MediaEventPayload;
use App\Support\Delivery\DeliveryAnswer;
use App\Support\Delivery\DeliveryRetry;
use App\Tasks\QueuedJobs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One instant message to one channel, posted outside the run that wrote the
 * notification. Carries the channel id, never its address — a credential has
 * no place in the queue. How the last try went stays on the channel, for the
 * settings page to tell.
 */
class DeliverChannelMessage implements ShouldQueue
{
    use Dispatchable, Queueable, SerializesModels;

    public int $tries = DeliveryRetry::TRIES;

    private readonly int $channelId;

    private readonly int $userId;

    private ?string $notificationId = null;

    public function __construct(NotificationChannel $channel, string $notificationId)
    {
        $this->channelId = $channel->id;
        $this->userId = $channel->user_id;
        $this->notificationId = $notificationId;

        // A database queue commits with the inbox or the change of mode.
        // Other queues, including synchronous delivery, must see the commit.
        if (QueuedJobs::table() === null) {
            $this->afterCommit();
        }
    }

    public function handle(ChannelRegistry $drivers, ChannelMessages $messages): void
    {
        // A job queued before inbox ids were carried cannot be matched safely.
        if ($this->notificationId === null) {
            return;
        }

        // A changed address invalidates the reservation. Read this same
        // channel again, stopping if it has left the owner's instant channels.
        do {
            $channel = NotificationChannel::query()
                ->delivering(ChannelMode::Instant)
                ->where('user_id', $this->userId)
                ->with('user')
                ->find($this->channelId);

            if ($channel === null || ($driver = $drivers->find($channel->driver)) === null) {
                return;
            }

            $notification = $channel->user->notifications()->where('type', MediaEvent::class)->find($this->notificationId);

            if ($notification === null) {
                return;
            }

            // The recipient's day or language may have changed in the queue.
            $message = $messages->message(MediaEventPayload::fromStored($notification->data), $channel->user);
            $delivery = ChannelDeliveries::claim($channel, [$this->notificationId]);
        } while ($delivery === null);

        if ($delivery->ids === []) {
            return;
        }

        try {
            $answer = $driver->deliver($message, $channel);
        } catch (Throwable $e) {
            // The request may have arrived. Do not retry an unknown outcome.
            report($e);
            $delivery->finish();
            $channel->currentDelivery()->update(['last_failure' => DeliveryAnswer::Unavailable]);

            return;
        }

        $retryAfter = DeliveryRetry::after($answer, $this->attempts());

        if ($retryAfter !== null) {
            $delivery->retry();
            $this->release($retryAfter);

            return;
        }

        DB::transaction(function () use ($answer, $channel, $delivery): void {
            // The queue's last attempt need not be the digest's last chance.
            // A switch back to instant must see the released reservation.
            if ($answer->isTemporary() && NotificationChannel::query()
                ->whereKey($channel->id)
                ->where('user_id', $channel->user_id)
                ->delivering(ChannelMode::Digest)
                ->exists()) {
                $delivery->retry();

                return;
            }

            $delivery->finish();
            $channel->currentDelivery()->update(['last_failure' => $answer->failure()]);
        });
    }
}
