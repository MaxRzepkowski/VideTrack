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
use App\Tasks\QueuedJobs;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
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
            [$keyColumn, $key] = $schema->hasColumn('notifications', 'dedup_key') ? [', dedup_key', ", json_extract(n.data, '$.key')"] : ['', ''];

            $carried = $database->affectingStatement(
                "INSERT OR IGNORE INTO notifications (id, type{$keyColumn}, notifiable_type, notifiable_id, data, read_at, created_at, updated_at) "
                ."SELECT n.id, n.type{$key}, n.notifiable_type, n.notifiable_id, n.data, n.read_at, n.created_at, n.updated_at "
                .'FROM replaced.notifications n '.sprintf($sameAccount, 'n.notifiable_id').' WHERE n.notifiable_type = ?',
                [(new User)->getMorphClass()],
            );

            // A replaced database from before the memory (a backup of a newer
            // version put back on an older one's data) has none to carry: its
            // notifications come over, what they said does not.
            $hasMemory = $schema->hasTable('notification_memory') && $this->replacedHas($database, 'notification_memory');
            if ($hasMemory) {
                // What was said since the backup, a later value on a topic over an earlier one.
                $database->statement(
                    'INSERT INTO notification_memory (user_id, key, value, said_at, forget_at) '
                    .'SELECT m.user_id, m.key, m.value, m.said_at, m.forget_at FROM replaced.notification_memory m '.sprintf($sameAccount, 'm.user_id').' WHERE true '
                    .'ON CONFLICT (user_id, key) DO UPDATE SET value = excluded.value, said_at = excluded.said_at, forget_at = excluded.forget_at '
                    .'WHERE excluded.said_at > notification_memory.said_at',
                );
            }

            if (! $schema->hasTable('notification_channels') || ! $this->replacedHas($database, 'notification_channels')) {
                return [$carried, false];
            }

            $database->update(
                'UPDATE notification_channels SET digest_sent_at = ('
                .'SELECT c.digest_sent_at FROM replaced.notification_channels c WHERE c.id = notification_channels.id) '
                .'WHERE id IN (SELECT c.id FROM replaced.notification_channels c '.sprintf($sameAccount, 'c.user_id')
                .' JOIN notification_channels here ON here.id = c.id AND here.user_id = c.user_id '
                .'WHERE c.digest_sent_at > COALESCE(here.digest_sent_at, \'\'))',
            );
        } finally {
            $database->statement('DETACH DATABASE replaced');
        }

        return [$carried, $hasMemory];
    }

    private function replacedHas(Connection $database, string $table): bool
    {
        return $database->table('replaced.sqlite_master')->where('type', 'table')->where('name', $table)->exists();
    }
}
