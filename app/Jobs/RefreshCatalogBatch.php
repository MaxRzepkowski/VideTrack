<?php

namespace App\Jobs;

use App\Actions\Media\AnnounceArchivedTitles;
use App\Actions\Media\RefreshDueTitles;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderRegistry;
use App\Jobs\Concerns\CarriesTaskRun;
use App\Jobs\Concerns\HandsOverWork;
use App\Jobs\Concerns\RunsAsTask;
use App\Models\TaskRun;
use App\Support\Sentences;
use App\Tasks\CatalogRefresh\CatalogRemovals;
use App\Tasks\CatalogRefresh\RefreshQueue;
use App\Tasks\CatalogRefresh\RefreshReason;
use App\Tasks\CatalogRefresh\RefreshTally;
use App\Tasks\CatalogRefresh\ReleaseChecks;
use App\Tasks\ProgressReporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * One stretch of the background refresh. It works through the queue for a
 * few minutes, then hands the rest to the next batch, so imports and
 * scrobbles get the worker in between, the worker may restart, and a run cut
 * short anywhere loses nothing: what was not asked still waits in the queue.
 * When only providers asked to be waited out are left, the next batch is
 * queued for when the first of them may be asked again.
 */
class RefreshCatalogBatch implements CarriesTaskRun, HandsOverWork, ShouldQueue
{
    use Dispatchable, Queueable, RunsAsTask;

    /** Seconds of asking a batch takes on, well inside its timeout. */
    public const WORK_SECONDS = 240;

    public int $timeout = 600;

    public int $maxExceptions = self::BREAKS_ALLOWED;

    private ?self $nextBatch = null;

    public function __construct(
        private readonly TaskRun $taskRun,
        private readonly RefreshTally $tally,
    ) {}

    public function handle(RefreshDueTitles $refresh, RefreshQueue $queue, AnnounceArchivedTitles $announceArchived, MediaTypeRegistry $types, ProviderRegistry $providers): void
    {
        $removals = new CatalogRemovals($this->taskRun->id);
        $progress = new ProgressReporter($this->taskRun);
        $tally = $refresh->execute($this->tally, now()->addSeconds(self::WORK_SECONDS), $progress, $removals);
        $now = now()->getTimestamp();

        if ($tally->processed > $this->tally->processed) {
            ReleaseChecks::queueIfRequested($this->taskRun);
        }

        // Between batches the worker serves the rest of the queue, so the
        // page says the run is waiting rather than stuck on its last title.
        if ($queue->hasDue($tally->skippedAt($now))) {
            $this->nextBatch = new self($this->taskRun, $tally);
            $progress->reportNow(__('tasks.progress_waiting_in_queue', ['done' => $tally->processed, 'total' => $tally->total()]));

            return;
        }

        $wake = $tally->nextWakeAfter($now);

        if ($wake !== null && $queue->hasDue($tally->stopped)) {
            $this->nextBatch = (new self($this->taskRun, $tally))->delay($wake - $now);
            $progress->reportNow(__('tasks.progress_waiting_for_provider', [
                'done' => $tally->processed,
                'total' => $tally->total(),
                'minutes' => (int) ceil(($wake - $now) / 60),
                'providers' => self::named(array_diff($tally->skippedAt($now), $tally->stopped), $providers),
            ]));

            return;
        }

        $tally = $removals->recoverDetails($tally);
        $tally = $tally->withNotified($announceArchived->execute($removals, $tally->archived));

        // Gone titles are listed too, so an operator sees exactly which
        // vanished upstream, not just how many; so are the titles that took
        // the most memory. None of it went wrong.
        DB::transaction(function () use ($tally, $types, $providers, $removals): void {
            $removals->finish();
            if ($tally->total() > 0) {
                ReleaseChecks::queueIfRequested($this->taskRun);
            }
            $this->taskRun->markSuccess($this->summary($tally, $types, $providers), $tally->errors, [...$tally->removed, ...$tally->kept, ...$tally->heavy, ...$tally->observations]);
        });
    }

    public function handOver(): ?object
    {
        return $this->nextBatch;
    }

    private function summary(RefreshTally $tally, MediaTypeRegistry $types, ProviderRegistry $providers): string
    {
        $refreshed = ['refreshed' => $tally->refreshedCount(), 'total' => $tally->total()];
        $reasons = $this->reasons($tally);
        $sentences = [$reasons === []
            ? __('tasks.summary_titles_refreshed', $refreshed)
            : __('tasks.summary_titles_refreshed_by_reason', [...$refreshed, 'reasons' => implode(__('common.count_separator'), $reasons)])];

        if ($tally->notified > 0) {
            $sentences[] = __('tasks.summary_notifications_sent', ['count' => $tally->notified]);
        }

        if ($tally->removed !== []) {
            $sentences[] = __('tasks.summary_removed_gone', ['count' => count($tally->removed)]);
        }

        if ($tally->kept !== []) {
            $sentences[] = __('tasks.summary_kept_with_user_data', ['count' => count($tally->kept)]);
        }

        foreach ($tally->measuredTypes as $type) {
            $sentences[] = __('tasks.summary_change_list_named', [
                'type' => $types->has($type) ? $types->get($type)->groupName() : $type,
                'named' => $tally->changedNamed[$type] ?? 0,
                'changed' => $tally->changed[$type] ?? 0,
            ]);
        }

        if ($tally->stopped !== []) {
            $sentences[] = __('tasks.summary_stopped_asking', ['providers' => self::named($tally->stopped, $providers)]);
        }

        return Sentences::joined($sentences);
    }

    /** @param  array<int, string>  $codes */
    private static function named(array $codes, ProviderRegistry $providers): string
    {
        return implode(__('common.count_separator'), array_map($providers->serviceName(...), $codes));
    }

    /**
     * How many titles each reason brought in and how many of them were refreshed.
     *
     * @return list<string>
     */
    private function reasons(RefreshTally $tally): array
    {
        $reasons = [];

        foreach (RefreshReason::cases() as $reason) {
            $planned = $tally->planned[$reason->value] ?? 0;

            if ($planned === 0) {
                continue;
            }

            $counts = ['refreshed' => $tally->refreshed[$reason->value] ?? 0, 'planned' => $planned];
            $reasons[] = match ($reason) {
                RefreshReason::Active => __('tasks.summary_reason_active', $counts),
                RefreshReason::Changed => __('tasks.summary_reason_changed', $counts),
                RefreshReason::Cycle => __('tasks.summary_reason_cycle', $counts),
            };
        }

        return $reasons;
    }
}
