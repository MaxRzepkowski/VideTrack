<?php

namespace App\Tasks\Maintenance\Checks;

use App\Enums\WebhookDeliveryStatus;
use App\Integrations\Import\ImportUploads;
use App\Integrations\Scrobble\DeliveryNote;
use App\Jobs\ProcessScrobbleEvent;
use App\Library\RecentViews;
use App\Models\NotificationMemory;
use App\Models\TaskRun;
use App\Models\WebhookDelivery;
use App\Support\Numbers;
use App\Tasks\Data\TaskLine;
use App\Tasks\Maintenance\CheckReport;
use App\Tasks\Maintenance\Contracts\MaintenanceCheck;
use App\Tasks\Maintenance\Data\CheckLine;
use App\Tasks\Maintenance\ExpiredKind;
use App\Tasks\Maintenance\Health\HealthMetric;
use App\Tasks\Maintenance\MaintenanceWindow;
use App\Tasks\QueuedJobs;
use App\Tasks\TaskWindows;
use ErrorException;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Nightly housekeeping, by `tracker.retention`: old task runs and
 * notifications, expired entries of the database and file caches, stale failed jobs,
 * webhook deliveries past their age or their cap, the tail of each
 * user's browsing history, the files of imports that never finished, and
 * password reset links once they expire.
 */
final readonly class ExpiredDataCleanup implements MaintenanceCheck
{
    public const CODE = 'expired-data';

    /** The file store writes the moment an entry expires as ten digits at the start of its file. */
    private const FILE_EXPIRY_DIGITS = 10;

    public function __construct(private RecentViews $recentViews, private ImportUploads $uploads) {}

    public function label(): string
    {
        return __('tasks.expired_data');
    }

    public function window(): MaintenanceWindow
    {
        return MaintenanceWindow::Nightly;
    }

    // After the orphans: what they leave in the history is pruned with the rest.
    public function order(): int
    {
        return 20;
    }

    public function applies(): bool
    {
        return true;
    }

    public function run(CheckReport $report): void
    {
        // What a passing notification said goes when the inbox would have let it go.
        NotificationMemory::query()->where('forget_at', '<', now())->delete();

        $removed = [
            ExpiredKind::TaskRuns->value => TaskWindows::prune(TaskRun::query()
                ->where('created_at', '<', now()->subDays(config()->integer('tracker.retention.task_runs_days')))),
            // Whichever store the cache uses now: an instance that moved it off
            // the database leaves the expired rows behind, and nothing reads them.
            ExpiredKind::Cache->value => DB::table(config()->string('cache.stores.database.table', 'cache'))
                ->where('expiration', '<', now()->getTimestamp())
                ->delete() + $this->pruneCacheFiles(),
            ExpiredKind::FailedJobs->value => DB::table(config()->string('queue.failed.table'))
                ->where('failed_at', '<', now()->subDays(config()->integer('tracker.retention.failed_jobs_days')))
                ->delete(),
            // Notifications are a feed, not an archive — the activity pages hold
            // the durable history.
            ExpiredKind::Notifications->value => DB::table('notifications')
                ->where('created_at', '<', now()->subDays(config()->integer('tracker.retention.notifications_days')))
                ->delete(),
            ExpiredKind::WebhookDeliveries->value => $this->pruneWebhookDeliveries(),
            // Trimmed here, not on every page view: a GET should not delete.
            ExpiredKind::RecentViews->value => $this->recentViews->prune(),
            ExpiredKind::ImportUploads->value => $this->uploads->prune(),
            // Kept by the address it went to, a link nobody used would outlive
            // an address the account has changed since.
            ExpiredKind::PasswordResets->value => DB::table(config()->string('auth.passwords.users.table'))
                ->where('created_at', '<', now()->subMinutes(config()->integer('auth.passwords.users.expire')))
                ->delete(),
        ];

        $report->measure(HealthMetric::ExpiredRemoved, array_sum($removed));

        foreach (ExpiredKind::cases() as $kind) {
            $state = $removed[$kind->value] === 0
                ? new TaskLine('tasks.removed_none')
                : new TaskLine('tasks.removed_count', ['count' => $removed[$kind->value]]);

            $report->add(CheckLine::row($kind->value, $kind->label(), $state));
        }

        if (array_sum($removed) > 0) {
            $report->note('tasks.removed_expired_data', [
                'runs' => $removed[ExpiredKind::TaskRuns->value],
                'cache' => $removed[ExpiredKind::Cache->value],
                'jobs' => $removed[ExpiredKind::FailedJobs->value],
                'notifications' => $removed[ExpiredKind::Notifications->value],
                'deliveries' => $removed[ExpiredKind::WebhookDeliveries->value],
                'views' => $removed[ExpiredKind::RecentViews->value],
                'uploads' => $removed[ExpiredKind::ImportUploads->value],
                'resets' => $removed[ExpiredKind::PasswordResets->value],
            ]);
        }
    }

    /**
     * The file store removes an expired entry only when it is read again, and
     * most never are (a provider's answer for a title nobody opens again):
     * left alone, they fill the storage volume. Each file starts with the
     * moment it expires, gone from that moment on as the store reads it; one
     * being written, or not the store's, does not read as a moment and stays.
     */
    private function pruneCacheFiles(): int
    {
        $directory = config()->string('cache.stores.file.path');

        if (! File::isDirectory($directory)) {
            return 0;
        }

        $now = now()->getTimestamp();
        $removed = 0;

        // One file at a time: a listing of the whole store would not fit the worker's memory.
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }

            try {
                $expires = file_get_contents($file->getPathname(), length: self::FILE_EXPIRY_DIGITS);
            } catch (ErrorException) {
                // Gone since it was found: the store removed it on a read.
                continue;
            }

            if ($expires !== false && strlen($expires) === self::FILE_EXPIRY_DIGITS && ctype_digit($expires)
                && (int) $expires <= $now && File::delete($file->getPathname())) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Two ceilings, because a webhook log fails two ways: it goes stale, and
     * a chatty server buries yesterday under today. Age prunes the first,
     * a per-endpoint cap the second.
     */
    private function pruneWebhookDeliveries(): int
    {
        $days = config()->integer('tracker.retention.webhook_deliveries_days');
        $rows = config()->integer('tracker.retention.webhook_deliveries_per_endpoint');

        DB::table('scrobble_receipts')->where('expires_at', '<=', now())->delete();

        // A sender can resume an interrupted synchronous request only
        // until its receipt expires. Queued work has its own lifetime.
        WebhookDelivery::query()->waitingForSender()
            ->whereNotIn('id', DB::table('scrobble_receipts')->whereNotNull('webhook_delivery_id')->select('webhook_delivery_id'))
            ->update(['status' => WebhookDeliveryStatus::Error, 'message' => DeliveryNote::ProcessingFailed->value]);

        // Errors logged without a retry marker can still have a queued
        // attempt. Once the queue drains these errors are safe to rotate.
        $legacy = WebhookDelivery::query()->whereNull('retrying')
            ->where('status', WebhookDeliveryStatus::Error->value)
            ->where('message', DeliveryNote::ProcessingFailed->value);
        if ($legacy->exists() && QueuedJobs::query()?->where('payload->data->commandName', ProcessScrobbleEvent::class)->doesntExist()) {
            $legacy->update(['retrying' => false]);
        }

        $finished = WebhookDelivery::query()->whereNotIn('id', WebhookDelivery::query()->pending()->select('id'));
        $ranked = (clone $finished)->select('id', 'created_at')
            ->selectRaw('row_number() over (partition by webhook_endpoint_id order by id desc) as position');

        $expired = DB::query()->fromSub($ranked, 'ranked')->select('id')
            ->where('created_at', '<', now()->subDays($days))
            ->orWhere('position', '>', $rows);

        return Numbers::intOrFail($finished->whereIn('id', $expired)->delete());
    }
}
