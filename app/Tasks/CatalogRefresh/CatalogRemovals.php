<?php

namespace App\Tasks\CatalogRefresh;

use App\Enums\TaskRunStatus;
use App\Models\MediaItem;
use App\Models\TaskRun;
use App\Support\QueryRow;
use Illuminate\Support\Facades\DB;

/** A worker retry receives the original batch payload, even after some titles were archived. */
final readonly class CatalogRemovals
{
    public function __construct(private int $runId) {}

    /** A restore or abandoned job hands its unfinished deliveries to a new run. */
    public function takeOverInterrupted(): void
    {
        DB::transaction(function (): void {
            // Pruning the failed run detaches its notices before the next refresh.
            $waiting = DB::table('catalog_removals')->whereNull('task_run_id')
                ->orWhereIn('task_run_id', TaskRun::query()->select('id')->where('status', TaskRunStatus::Failure));

            DB::table('catalog_removals')->insertOrIgnoreUsing(
                ['task_run_id', 'user_id', 'media_item_id'],
                DB::query()->fromSub(clone $waiting, 'interrupted')->where('notified', false)
                    ->selectRaw('?, user_id, media_item_id', [$this->runId]),
            );
            $waiting->delete();
        });
    }

    /** @param  list<int>  $users */
    public function record(int $rootId, array $users): void
    {
        DB::table('catalog_removals')->insertOrIgnore(array_map(fn (int $userId): array => [
            'task_run_id' => $this->runId,
            'user_id' => $userId,
            'media_item_id' => $rootId,
        ], $users));
    }

    /**
     * Include notices carried by batches queued before the upgrade.
     *
     * @param  array<int, list<int>>  $carried
     * @return array<int, list<MediaItem>>
     */
    public function pending(array $carried): array
    {
        $rows = DB::table('catalog_removals')->where('task_run_id', $this->runId)
            ->orderBy('media_item_id')->get();

        foreach ($rows as $row) {
            $userId = QueryRow::int($row, 'user_id');
            if ((bool) $row->notified) {
                unset($carried[$userId]);
            } else {
                $carried[$userId][] = QueryRow::int($row, 'media_item_id');
            }
        }

        $titles = MediaItem::query()->whereNotNull('gone_at')->whereIn('id', array_merge([], ...array_values($carried)))->get()->keyBy('id');
        $pending = [];
        foreach ($carried as $userId => $ids) {
            foreach (array_unique($ids) as $id) {
                $title = $titles->get($id);
                if ($title !== null) {
                    $pending[$userId][] = $title;
                }
            }
        }

        return $pending;
    }

    /** Rebuild the summary even if the worker lost the tally after archiving a title. */
    public function recoverDetails(RefreshTally $tally): RefreshTally
    {
        $ids = DB::table('catalog_removals')->where('task_run_id', $this->runId)->select('media_item_id');
        foreach (MediaItem::query()->whereNotNull('gone_at')->whereIn('id', $ids)->get() as $title) {
            $tally = $tally->withKept($title);
        }

        return $tally;
    }

    /** Once the run succeeds, even notices declined by user preferences are settled. */
    public function finish(): void
    {
        DB::table('catalog_removals')->where('task_run_id', $this->runId)->delete();
    }

    public function notified(int $userId): void
    {
        DB::table('catalog_removals')->where('task_run_id', $this->runId)
            ->where('user_id', $userId)->update(['notified' => true]);
    }

    public function sentCount(): int
    {
        return DB::table('catalog_removals')->where('task_run_id', $this->runId)
            ->where('notified', true)->distinct()->count('user_id');
    }
}
