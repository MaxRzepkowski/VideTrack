<?php

namespace App\Notifications\Channels;

use App\Models\NotificationChannel;
use App\Models\User;
use App\Notifications\Channels\Data\ChannelDigest;
use App\Notifications\Channels\Data\InterruptedDigest;
use App\Notifications\MediaEvent;
use App\Support\Delivery\DeliveryAnswer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The daily digest: one summary per digest channel of the notifications
 * since that channel's previous digest. A channel's turn comes once its
 * owner's LOCAL clock passes the fixed digest hour, and its `digest_sent_at`
 * claims the day's slot — a run repeated the same day never doubles a
 * digest, and a run after downtime still delivers (any hour past the slot
 * counts, not just the exact one).
 */
final readonly class DailyDigests
{
    /** Local hour a digest goes out at (fixed, in each user's timezone). */
    public const HOUR = 8;

    /**
     * How far back a digest reaches at most: past a night of downtime, but a
     * channel switched off for a month starts again without the month.
     */
    public const MAX_WINDOW_DAYS = 2;

    private const BATCH = 200;

    public function __construct(
        private ChannelMessages $messages,
        private ChannelRegistry $drivers,
        private UserChannels $instant,
    ) {}

    public function send(): DigestRun
    {
        $run = new DigestRun;
        $run->failed += $this->instant->resumeHandovers();

        $users = User::query()
            ->whereHas('notificationChannels', fn (Builder $channels) => $channels->delivering(ChannelMode::Digest))
            ->with(['notificationChannels' => fn (HasMany $channels) => $channels->delivering(ChannelMode::Digest)->orderBy('id')])
            ->lazyById(self::BATCH);

        foreach ($users as $user) {
            $this->sendFor($user, $user->notificationChannels, $run);
        }

        return $run;
    }

    /**
     * @param  Collection<int, NotificationChannel>  $channels  the user's digest channels
     */
    private function sendFor(User $user, Collection $channels, DigestRun $run): void
    {
        $local = now($user->preferences->effectiveTimezone());

        if ($local->hour < self::HOUR) {
            $run->waiting += $channels->count();

            return;
        }

        // The hour on the clock, not hours since midnight: on the day the
        // clocks move those are not the same hour.
        $slot = $local->copy()->setTime(self::HOUR, 0);
        $due = $channels->filter(fn (NotificationChannel $channel): bool => $channel->digest_sent_at === null || $channel->digest_sent_at->lessThan($slot));
        $run->done += $channels->count() - $due->count();

        if ($due->isEmpty()) {
            return;
        }

        // One read for every due channel of the user: from the earliest
        // window, each channel then takes what falls in its own. It reads up
        // to the start of this second and claims that moment, so whatever is
        // written while the digests go out opens the next window instead of
        // falling between two.
        $readAt = now()->startOfSecond();
        $notifications = $user->notifications()
            ->where('type', MediaEvent::class)
            ->where('created_at', '>=', $due->map(self::windowStart(...))->min())
            ->where('created_at', '<', $readAt)
            // The relation reads newest first; a digest tells the day in order.
            ->reorder()
            ->oldest()
            ->orderBy('id')
            ->get();

        /** @var array<string, ChannelDigest|null> $digests by selected notification ids */
        $digests = [];

        foreach ($due as $channel) {
            $driver = $this->drivers->find($channel->driver);

            // A kind of channel the instance no longer offers.
            if ($driver === null) {
                continue;
            }

            $window = self::windowStart($channel);
            $entries = $notifications->filter(fn (DatabaseNotification $notification): bool => $notification->created_at?->greaterThanOrEqualTo($window) === true);
            $delivery = $channel->currentDelivery()->where('digest_sent_at', $channel->digest_sent_at);

            if ($entries->isEmpty()) {
                $run->empty += $delivery->update(['digest_sent_at' => $readAt]);

                continue;
            }

            $claim = ChannelDeliveries::claim($channel, array_values($entries->map(fn (DatabaseNotification $notification): string => $notification->id)->all()));

            if ($claim === null) {
                continue;
            }

            // Channels with the same window may have delivered different
            // entries instantly before switching to a digest.
            $selected = $entries->filter(fn (DatabaseNotification $notification): bool => isset($claim->ids[$notification->id]))->values();
            $key = implode('|', $selected->modelKeys());

            if (! array_key_exists($key, $digests)) {
                $digests[$key] = $this->messages->digest($selected, $user);
            }

            $digest = $digests[$key];

            if ($digest === null) {
                // Today's slot is claimed even with nothing to send, so the
                // next window starts from today's digest.
                $run->empty += $delivery->update(['digest_sent_at' => $readAt]);

                continue;
            }

            // The previous request may have taken long enough for the user to
            // remove this channel or change its address, mode or switch.
            if (! $delivery->exists()) {
                if (! $this->retry($channel, $claim)) {
                    $run->failed++;
                }

                continue;
            }

            try {
                $answers = $driver->deliverDigest($digest, $channel);
            } catch (Throwable $e) {
                // The driver did not say how much arrived. Replaying a possibly
                // delivered part would duplicate it, so close just this window.
                report($e);
                $claim->finish();
                $delivery->update(['last_failure' => DeliveryAnswer::Unavailable, 'digest_sent_at' => $readAt]);
                $run->failed++;

                continue;
            }

            if ($answers instanceof InterruptedDigest) {
                $this->retry($channel, $claim, $answers->deliveredIds) ? $run->waiting++ : $run->failed++;

                continue;
            }

            $last = end($answers);

            // The service down or busy before anything went out: the slot
            // stays free and the next hourly run sends the same day. Once part
            // of it is out, or the service refused it for good, the day is
            // done — a second attempt would repeat what the channel already shows.
            $retryable = $last->isTemporary() && count($answers) === 1;

            $retryable ? $this->retry($channel, $claim) : $claim->finish();

            $delivery->update([
                'last_failure' => $last->failure(),
                ...($retryable ? [] : ['digest_sent_at' => $readAt]),
            ]);

            $last === DeliveryAnswer::Delivered ? $run->sent++ : $run->failed++;
        }
    }

    /**
     * A switch during a request could not enqueue the reserved entries.
     *
     * @param  list<string>  $deliveredIds
     */
    private function retry(NotificationChannel $channel, ChannelDeliveries $claim, array $deliveredIds = []): bool
    {
        $claim->retry($deliveredIds);

        $remaining = array_diff_key($claim->ids, array_fill_keys($deliveredIds, true));

        return $this->instant->handover($channel->id, $channel->user_id, array_keys($remaining));
    }

    /** Where a channel's digest starts: its last digest, at most MAX_WINDOW_DAYS back. */
    public static function windowStart(NotificationChannel $channel): Carbon
    {
        $furthest = now()->subDays(self::MAX_WINDOW_DAYS);

        return $channel->digest_sent_at?->greaterThan($furthest) === true ? $channel->digest_sent_at : $furthest;
    }
}
