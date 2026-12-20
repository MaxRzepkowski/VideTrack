<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Carries what the inbox already said into the notification memory: each
 * kept notification's key as a fact, and for a release date or a show's
 * status the latest key said about its subject. A key's subject is the key
 * without its value: the date (with its precision) or the status slug at the
 * end.
 *
 * A passing fact (a day's release or move, a title gone) is forgotten when
 * the inbox would let its notification go, as the instance does for new ones.
 *
 * `down()` empties the memory. Rolled back past the next migration too, the
 * notifications get their key column back empty, so the version before may
 * tell again what its inbox still holds.
 */
return new class extends Migration
{
    private const BATCH = 500;

    /** Keys about a value that can change back, and how to tell their subject from the value. */
    /** Keys tied to a day or a week, or of a title gone: kept as long as the inbox keeps notifications. */
    private const PASSING = '/^(released|home-release|episodes_released|episodes_moved|titles_removed|collection_removed):/';

    private const SUBJECTS = [
        '/^(date_changed:.+):\d{4}-\d{2}-\d{2}(:(month|quarter|year))?$/',
        '/^(show_status:.+):[a-z0-9-]+$/',
    ];

    public function up(): void
    {
        $facts = [];
        $latest = [];

        $notifications = DB::table('notifications')
            ->join('users', 'users.id', '=', 'notifications.notifiable_id')
            ->whereNotNull('notifications.dedup_key')
            ->orderBy('notifications.created_at')
            ->orderBy('notifications.id')
            ->get(['notifications.notifiable_id as user_id', 'notifications.dedup_key as dedup_key', 'notifications.created_at as created_at']);

        foreach ($notifications as $notification) {
            if (! is_numeric($notification->user_id) || ! is_string($notification->dedup_key)) {
                continue;
            }

            $userId = (int) $notification->user_id;
            $key = $notification->dedup_key;
            $saidAt = is_string($notification->created_at) ? CarbonImmutable::parse($notification->created_at) : now()->toImmutable();
            $subject = $this->subjectOf($key);

            if ($subject === null) {
                $forgetAt = preg_match(self::PASSING, $key) === 1 ? $saidAt->addDays(config()->integer('tracker.retention.notifications_days')) : null;
                $facts["{$userId}|{$key}"] = ['user_id' => $userId, 'key' => $key, 'value' => null, 'said_at' => $saidAt, 'forget_at' => $forgetAt];
            } else {
                // Read oldest first: the last one standing is the latest said.
                $latest["{$userId}|{$subject}"] = ['user_id' => $userId, 'key' => $subject, 'value' => $key, 'said_at' => $saidAt, 'forget_at' => null];
            }
        }

        foreach (array_chunk([...array_values($facts), ...array_values($latest)], self::BATCH) as $rows) {
            DB::table('notification_memory')->insertOrIgnore($rows);
        }
    }

    public function down(): void
    {
        DB::table('notification_memory')->delete();
    }

    private function subjectOf(string $key): ?string
    {
        foreach (self::SUBJECTS as $pattern) {
            if (preg_match($pattern, $key, $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }
};
