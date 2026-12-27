<?php

namespace App\Actions\Media;

use App\Events\Media\MediaEventDetected;
use App\Models\NotificationMemory;
use App\Models\User;
use App\Notifications\MediaEvent;
use App\Notifications\MediaEventPayload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LogicException;

/**
 * Delivers one media event to one user, once: an event is about the position
 * (user, item, event kind), never about the source — a followed actor in a
 * followed show still yields ONE ping, and a catch-up re-run never doubles a
 * day's releases. What was said is remembered apart from the inbox, for
 * good unless the event passes with its day (`forgottenWithInbox`): a
 * cleared or deleted notification does not come back. An event
 * about a value that can change back (its `topic`) is news again whenever
 * the value differs from the one last said.
 */
final readonly class SendMediaNotification
{
    /**
     * @return bool whether a notification was actually created
     */
    public function execute(User $user, MediaEventPayload $event): bool
    {
        $notification = new MediaEvent($event);

        // The memory and the notification (with its queued channel
        // deliveries) are written together, or neither is.
        $sent = DB::transaction(function () use ($user, $event, $notification): bool {
            // What the event settles holds whether or not it is news itself.
            $this->settle($user, $event);

            if (! $this->claim($user, $event)) {
                return false;
            }

            $user->notify($notification);

            return true;
        });

        if (! $sent) {
            return false;
        }

        // The user's own channels ride on the notification (MediaEvent::via);
        // whatever else carries the same fact subscribes here rather than
        // re-running the detection itself.
        Event::dispatch(new MediaEventDetected(
            userId: $user->id,
            event: $event,
            notificationId: $notification->id ?? throw new LogicException('A media event has its id from the start.'),
        ));

        return true;
    }

    /**
     * Records the event as said, answering whether it is news. Each write is
     * one statement that only one run can win, so two runs at once say it
     * once.
     */
    private function claim(User $user, MediaEventPayload $event): bool
    {
        if ($event->topic === null) {
            return $this->remember($user, $event->key, null, $event->forgottenWithInbox);
        }

        $moved = NotificationMemory::query()
            ->where('user_id', $user->id)
            ->where('key', $event->topic)
            ->where(fn (Builder $said) => $said->whereNull('value')->orWhere('value', '!=', $event->key))
            ->update(['value' => $event->key, 'said_at' => now()]);

        return $moved > 0 || $this->remember($user, $event->topic, $event->key, passing: false);
    }

    /** Whether the row was new: one already there means it was said. */
    private function remember(User $user, string $key, ?string $value, bool $passing): bool
    {
        return NotificationMemory::query()->insertOrIgnore([
            'user_id' => $user->id,
            'key' => $key,
            'value' => $value,
            'said_at' => now(),
            'forget_at' => $this->forgetAt($passing),
        ]) > 0;
    }

    private function settle(User $user, MediaEventPayload $event): void
    {
        foreach ($event->settles as $topic => $key) {
            NotificationMemory::query()->upsert(
                ['user_id' => $user->id, 'key' => $topic, 'value' => $key, 'said_at' => now(), 'forget_at' => $this->forgetAt($event->forgottenWithInbox)],
                ['user_id', 'key'],
                ['value', 'said_at'],
            );
        }
    }

    /** Null for what is remembered for good. */
    private function forgetAt(bool $passing): ?Carbon
    {
        return $passing ? now()->addDays(config()->integer('tracker.retention.notifications_days')) : null;
    }
}
