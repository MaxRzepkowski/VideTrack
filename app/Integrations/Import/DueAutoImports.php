<?php

namespace App\Integrations\Import;

use App\Enums\TaskRunStatus;
use App\Integrations\Connections\ConnectionStatus;
use App\Integrations\Import\Contracts\ReadsFromConnection;
use App\Jobs\RunImport;
use App\Models\ServiceConnection;
use App\Models\TaskRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The connections a source should read on its own now: switched on, still
 * let in by the service, not read within the source's pace. One whose run is
 * queued or at work is not given a second.
 */
final readonly class DueAutoImports
{
    /**
     * Started a few minutes early so a source whose last run took a minute
     * does not slip to the following check.
     */
    private const SLACK_MINUTES = 5;

    /**
     * With each connection's user.
     *
     * @return Collection<int, ServiceConnection>
     */
    public function of(ReadsFromConnection $source): Collection
    {
        $due = now()->subMinutes(max(1, $source->autoImportMinutes() - self::SLACK_MINUTES));

        return ServiceConnection::query()
            ->where('service', $source->connectionService())
            ->where('auto_import', true)
            ->where('status', ConnectionStatus::Active)
            ->where(fn (Builder $query): Builder => $query->whereNull('last_imported_at')->orWhere('last_imported_at', '<=', $due))
            ->whereNotIn('user_id', $this->usersImporting($source->code()))
            ->with('user')
            ->get();
    }

    /**
     * @return Builder<TaskRun>
     */
    private function usersImporting(string $code): Builder
    {
        return TaskRun::query()
            ->select('user_id')
            // One NULL among them would leave NOT IN without an answer for anybody.
            ->whereNotNull('user_id')
            ->where('name', ImportSourceRegistry::taskName($code))
            ->whereIn('status', TaskRunStatus::open())
            // A row a killed worker left behind never blocks the connection
            // for good: past twice the run's time limit it is not in flight.
            ->where('queued_at', '>', now()->subSeconds(2 * RunImport::TIMEOUT_SECONDS));
    }
}
