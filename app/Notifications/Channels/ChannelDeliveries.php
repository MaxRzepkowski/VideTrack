<?php

namespace App\Notifications\Channels;

use App\Models\NotificationChannel;
use App\Models\User;
use App\Notifications\MediaEvent;
use App\Support\QueryRow;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;
use UnexpectedValueException;

/**
 * An instant job and a digest compete for the same notification on the same
 * channel. Reserve the entries before handing them to the driver. Only an
 * interruption before sending or an explicit retryable failure hands them
 * back. A lost answer may have made it to the receiver, so it leaves the
 * receipt in place.
 */
final readonly class ChannelDeliveries
{
    private const PENDING_MINUTES = 5;

    /** @param  array<string, true>  $ids */
    private function __construct(private NotificationChannel $channel, public array $ids) {}

    /**
     * Null when the channel has changed or a previous request is still in
     * flight. In that case the digest must leave its window open.
     *
     * @param  list<string>  $ids
     */
    public static function claim(NotificationChannel $channel, array $ids): ?self
    {
        return DB::transaction(function () use ($channel, $ids): ?self {
            $current = $channel->currentDelivery();

            if ($channel->mode === ChannelMode::Digest) {
                $current->where('digest_sent_at', $channel->digest_sent_at);

                // Wait for a possible temporary refusal. A worker that died
                // leaves a receipt but must not hold up the whole channel.
                if (self::receipts($channel, $ids)->where('pending_at', '>=', now()->subMinutes(self::PENDING_MINUTES))->exists()) {
                    return null;
                }
            }

            if (! $current->exists()) {
                return null;
            }

            // Only inbox entries that still belong to the channel's owner.
            // One bound array keeps a large digest below SQLite's parameter limit.
            $entries = DB::table('notifications')
                ->selectRaw('?, id, ?', [$channel->id, now()])
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $channel->user_id)
                ->where('type', MediaEvent::class)
                ->whereRaw('id IN (SELECT value FROM json_each(?))', [json_encode($ids, JSON_THROW_ON_ERROR)]);

            $rows = DB::selectFromWriteConnection(
                'INSERT OR IGNORE INTO notification_channel_deliveries (notification_channel_id, notification_id, pending_at) '
                .$entries->toSql().' RETURNING notification_id',
                $entries->getBindings(),
            );

            $claimed = [];
            foreach ($rows as $row) {
                if (! $row instanceof stdClass) {
                    throw new UnexpectedValueException('Expected a delivery receipt.');
                }

                $claimed[QueryRow::text($row, 'notification_id')] = true;
            }

            return new self($channel, $claimed);
        });
    }

    public function finish(): void
    {
        self::receipts($this->channel, array_keys($this->ids))->update(['pending_at' => null]);
    }

    /** @param  list<string>  $deliveredIds  keep the receipts for any completed parts */
    public function retry(array $deliveredIds = []): void
    {
        if ($deliveredIds === []) {
            self::receipts($this->channel, array_keys($this->ids))->delete();

            return;
        }

        $delivered = array_intersect_key($this->ids, array_fill_keys($deliveredIds, true));
        $remaining = array_diff_key($this->ids, $delivered);

        DB::transaction(function () use ($remaining, $delivered): void {
            self::receipts($this->channel, array_keys($delivered))->update(['pending_at' => null]);
            self::receipts($this->channel, array_keys($remaining))->delete();
        });
    }

    /** @param  list<string>  $ids */
    private static function receipts(NotificationChannel $channel, array $ids): Builder
    {
        return DB::table('notification_channel_deliveries')
            ->where('notification_channel_id', $channel->id)
            ->whereRaw('notification_id IN (SELECT value FROM json_each(?))', [json_encode($ids, JSON_THROW_ON_ERROR)]);
    }
}
