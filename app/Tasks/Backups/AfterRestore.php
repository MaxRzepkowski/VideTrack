<?php

namespace App\Tasks\Backups;

use App\Enums\TaskRunStatus;
use App\Enums\WebhookDeliveryStatus;
use App\Integrations\Scrobble\DeliveryNote;
use App\Models\MaintenanceCheckState;
use App\Models\TaskRun;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Support\Numbers;
use App\Support\QueryRow;
use App\Tasks\QueuedJobs;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;

/**
 * What a database put back from a backup needs before the instance starts on
 * it. The work its queue held when the backup was made is dropped: it belongs
 * to a moment that has passed (an import of a file long gone, the backup run
 * itself). The task runs it shows at work end as cut off, and the checks at
 * work go back to unchecked, so the start runs them again. And what the
 * replaced database knows went out (notifications, what they said and the
 * channels' digests) is carried over, so the instance does not send it again.
 */
final readonly class AfterRestore
{
    private const INSERT_MEMORY = 'INSERT INTO notification_memory (user_id, key, value, said_at, forget_at) ';

    private const KEEP_NEWEST = ' ON CONFLICT (user_id, key) DO UPDATE SET value = excluded.value, said_at = excluded.said_at, forget_at = excluded.forget_at '
        .'WHERE excluded.said_at > notification_memory.said_at';

    // Five parameters per row, within SQLite's original 999 parameter limit.
    private const MEMORY_BATCH = 150;

    /**
     * @param  string  $connection  the connection that opens the restored file
     * @param  ?string  $replaced  the previous database, if available
     * @return list<string> what was done, for the operator
     */
    public function settle(string $connection, ?string $replaced): array
    {
        $database = DB::connection($connection);
        $said = [];

        $dropped = $this->dropQueuedWork($database);
        $ended = $this->endRunsAtWork($connection, $database);
        [$carried, $complete] = $this->carryOverWhatWasSent($database, $replaced);

        if ($dropped > 0) {
            $said[] = "Dropped {$dropped} queued jobs the backup held.";
        }

        if ($ended > 0) {
            $said[] = "Ended {$ended} runs the backup showed at work.";
        }

        if ($carried > 0) {
            $said[] = "Carried over {$carried} ".Str::plural('notification', $carried).' sent after the backup.';
        }

        if (! $complete) {
            $said[] = 'Warning: The delivery history is incomplete. When VideTrack catches up, notifications sent since the backup may go out again.';
        }

        return $said;
    }

    private function dropQueuedWork(Connection $database): int
    {
        $table = QueuedJobs::table();

        if ($table === null || ! $database->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        // The discarded jobs cannot finish their deliveries. Keep receipts
        // for completed work only, so a sender may retry the interrupted work.
        return $database->transaction(function () use ($database, $table): int {
            $dropped = $database->table($table)->delete();
            $schema = $database->getSchemaBuilder();
            if (! $schema->hasTable('webhook_deliveries')) {
                return $dropped;
            }

            $deliveries = WebhookDelivery::on($database->getName());
            $failure = ['status' => WebhookDeliveryStatus::Error->value, 'message' => DeliveryNote::ProcessingFailed->value];
            if ($schema->hasColumn('webhook_deliveries', 'retrying')) {
                $deliveries->pending();
                $database->table('scrobble_receipts')->whereIn('webhook_delivery_id', (clone $deliveries)->select('id'))->delete();
                $deliveries->update([...$failure, 'retrying' => false]);
            } else {
                $deliveries->where('status', WebhookDeliveryStatus::Received->value)->update($failure);
            }

            return $dropped;
        });
    }

    private function endRunsAtWork(string $connection, Connection $database): int
    {
        $schema = $database->getSchemaBuilder();
        $ended = 0;

        if ($schema->hasTable((new TaskRun)->getTable())) {
            // The snapshot shows no end to these runs. Keep them in the
            // history as failures, but leave the end unknown so catch-up
            // can distinguish them from jobs that reported a real failure.
            $ended += TaskRun::on($connection)->whereIn('status', TaskRunStatus::open())->update([
                'status' => TaskRunStatus::Failure->value,
                'summary' => __('tasks.run_cut_off_by_restore'),
                'finished_at' => null,
            ]);
        }

        // Not a failure of the check: it was cut off, and the start's catch-up runs it again.
        if ($schema->hasTable((new MaintenanceCheckState)->getTable())) {
            $ended += Numbers::int(MaintenanceCheckState::on($connection)->whereIn('status', TaskRunStatus::open())->delete()) ?? 0;
        }

        return $ended;
    }

    /**
     * Only for an account that is the same one in both databases: an id the
     * replaced database gave to an account made after the backup belongs to
     * nobody here, or to someone else. A replaced database that cannot be
     * read (a failed disk) has nothing to carry over: the query fails, and
     * the operator hears so.
     *
     * @return array{int, bool} notifications added and whether the delivery history was available in full
     */
    private function carryOverWhatWasSent(Connection $database, ?string $replaced): array
    {
        $schema = $database->getSchemaBuilder();

        if ($replaced === null || ! $schema->hasTable('notifications')) {
            return [0, false];
        }

        // An unreadable disk cannot supply delivery history. Once attached,
        // a failure to copy known history must abort the replacement.
        try {
            $database->statement('ATTACH DATABASE ? AS replaced', [$replaced]);
        } catch (QueryException) {
            return [0, false];
        }

        try {
            if (! $this->replacedHas($database, 'notifications') || ! $this->replacedHas($database, 'users')) {
                return [0, false];
            }

            $sameAccount = 'JOIN users u ON u.id = %s JOIN replaced.users r ON r.id = u.id AND r.created_at IS u.created_at';

            // A backup from before the notification memory keeps each key on
            // its notification: the key the notification holds goes there,
            // and the backup's own migration remembers it.
            $storedKey = "CASE WHEN json_type(CASE WHEN json_valid(n.data) THEN n.data END, '$.key') = 'text' THEN json_extract(n.data, '$.key') END";
            if ($schema->hasColumn('replaced.notifications', 'dedup_key')) {
                $storedKey = "COALESCE(NULLIF(n.dedup_key, ''), {$storedKey})";
            }
            $carried = $this->carryInbox($database, $sameAccount, $storedKey);

            $hasMemory = $schema->hasTable('notification_memory') && $this->replacedHas($database, 'notification_memory');
            if ($hasMemory) {
                // What was said since the backup, a later value on a topic over an earlier one.
                $database->statement(
                    self::INSERT_MEMORY
                    .'SELECT m.user_id, m.key, m.value, m.said_at, m.forget_at FROM replaced.notification_memory m '.sprintf($sameAccount, 'm.user_id').' WHERE true'
                    .self::KEEP_NEWEST,
                );
            } elseif ($schema->hasTable('notification_memory')) {
                $this->rememberLegacyInbox($database, sprintf($sameAccount, 'n.notifiable_id'), $storedKey);
            }

            if (! $schema->hasTable('notification_channels') || ! $this->replacedHas($database, 'notification_channels')) {
                return [$carried, false];
            }

            // A channel can change address and mode but cannot hand its
            // delivery history to another channel or account after a restore.
            $sameChannel = 'FROM replaced.notification_channels c '.sprintf($sameAccount, 'c.user_id')
                .' JOIN notification_channels here ON here.id = c.id AND here.user_id = c.user_id AND here.created_at IS c.created_at ';

            $hasReceipts = $schema->hasTable('notification_channel_deliveries') && $this->replacedHas($database, 'notification_channel_deliveries');
            if ($hasReceipts) {
                $database->statement(
                    'INSERT INTO notification_channel_deliveries (notification_channel_id, notification_id) '
                    .'SELECT c.id, n.id '.$sameChannel
                    .'JOIN replaced.notification_channel_deliveries d ON d.notification_channel_id = c.id '
                    .'JOIN notifications n ON n.id = d.notification_id AND n.notifiable_id = c.user_id '
                    .'WHERE n.notifiable_type = ? '
                    .'ON CONFLICT (notification_channel_id, notification_id) DO UPDATE SET pending_at = NULL',
                    [(new User)->getMorphClass()],
                );
            }

            $database->update(
                'UPDATE notification_channels SET digest_sent_at = ('
                .'SELECT c.digest_sent_at FROM replaced.notification_channels c WHERE c.id = notification_channels.id) '
                .'WHERE id IN (SELECT c.id '.$sameChannel
                .'WHERE c.digest_sent_at > COALESCE(here.digest_sent_at, \'\'))',
            );
        } finally {
            $database->statement('DETACH DATABASE replaced');
        }

        return [$carried, $hasMemory && $hasReceipts];
    }

    /**
     * The old inbox allowed one notification per key. A status can change
     * back, so copy every distinct notification first. Only the latest one
     * for each account and key needs the key for the upcoming migration.
     */
    private function carryInbox(Connection $database, string $sameAccount, string $storedKey): int
    {
        return $database->transaction(function () use ($database, $sameAccount, $storedKey): int {
            $owner = [(new User)->getMorphClass()];
            $carried = $database->affectingStatement(
                'INSERT INTO notifications (id, type, notifiable_type, notifiable_id, data, read_at, created_at, updated_at) '
                .'SELECT n.id, n.type, n.notifiable_type, n.notifiable_id, n.data, n.read_at, n.created_at, n.updated_at '
                .'FROM replaced.notifications n '.sprintf($sameAccount, 'n.notifiable_id').' WHERE n.notifiable_type = ? '
                .'ON CONFLICT (id) DO NOTHING',
                $owner,
            );

            if (! $database->getSchemaBuilder()->hasColumn('notifications', 'dedup_key')) {
                return $carried;
            }

            $ranked = 'WITH keyed AS ('
                ."SELECT h.id, h.notifiable_id, h.created_at, COALESCE(h.dedup_key, {$storedKey}) AS event_key "
                .'FROM notifications h '.sprintf($sameAccount, 'h.notifiable_id')
                .' LEFT JOIN replaced.notifications n ON n.id = h.id AND n.notifiable_id = h.notifiable_id AND n.notifiable_type = h.notifiable_type '
                .'WHERE h.notifiable_type = ?), ranked AS ('
                .'SELECT id, event_key, row_number() OVER (PARTITION BY notifiable_id, event_key ORDER BY created_at DESC, id DESC) AS position '
                .'FROM keyed WHERE event_key IS NOT NULL) ';

            // Release the older key before assigning it under the unique index.
            $database->statement(
                $ranked.'UPDATE notifications SET dedup_key = NULL '
                .'WHERE dedup_key IS NOT NULL AND id IN (SELECT id FROM ranked WHERE position > 1)',
                $owner,
            );
            $database->statement(
                $ranked.'UPDATE notifications SET dedup_key = ranked.event_key FROM ranked '
                .'WHERE notifications.id = ranked.id AND ranked.position = 1 AND notifications.dedup_key IS NULL',
                $owner,
            );

            return $carried;
        });
    }

    /**
     * A newer backup has already migrated its inbox. Interpret keys from
     * the older database as that migration would, newest first to break
     * ties within a second without replacing a newer value in the backup.
     */
    private function rememberLegacyInbox(Connection $database, string $sameAccount, string $storedKey): void
    {
        $inbox = LazyCollection::make(fn () => $database->cursor(
            "SELECT n.notifiable_id, datetime(n.created_at) AS said_at, {$storedKey} AS legacy_key FROM replaced.notifications n {$sameAccount} "
            .'WHERE n.notifiable_type = ? ORDER BY said_at DESC, n.id DESC',
            [(new User)->getMorphClass()],
        ));

        foreach ($inbox->chunk(self::MEMORY_BATCH) as $batch) {
            $dated = [];
            $undated = [];
            foreach ($batch as $row) {
                $key = QueryRow::textOrNull($row, 'legacy_key');
                if ($key === null || $key === '') {
                    continue;
                }

                $said = QueryRow::momentOrNull($row, 'said_at');
                $topic = preg_match('/^(date_changed:.+):\d{4}-\d{2}-\d{2}(?::(?:month|quarter|year))?$/', $key, $matches)
                    || preg_match('/^(show_status:.+):[a-z0-9-]+$/', $key, $matches);
                $passing = preg_match('/^(released|home-release|episodes_released|episodes_moved|titles_removed|collection_removed):/', $key);
                $at = $said ?? now()->toImmutable();
                $forget = $passing ? $at->addDays(config()->integer('tracker.retention.notifications_days')) : null;
                $memory = [QueryRow::int($row, 'notifiable_id'), $matches[1] ?? $key, $topic ? $key : null, $at, $forget];

                // A notification with no date can fill a gap, never overrule a known value.
                if ($said === null) {
                    $undated[] = $memory;
                } else {
                    $dated[] = $memory;
                }
            }

            foreach ([self::KEEP_NEWEST => $dated, ' ON CONFLICT DO NOTHING' => $undated] as $conflict => $rows) {
                if ($rows !== []) {
                    $values = implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?, ?)'));
                    $database->statement(self::INSERT_MEMORY.'VALUES '.$values.$conflict, array_merge(...$rows));
                }
            }
        }
    }

    private function replacedHas(Connection $database, string $table): bool
    {
        return $database->table('replaced.sqlite_master')->where('type', 'table')->where('name', $table)->exists();
    }
}
