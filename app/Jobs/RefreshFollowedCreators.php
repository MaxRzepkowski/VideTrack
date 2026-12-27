<?php

namespace App\Jobs;

use App\Actions\Media\SyncCreatorTitles;
use App\Catalog\Creators\Creators;
use App\Catalog\Creators\CreatorTable;
use App\Catalog\ProviderHealth;
use App\Catalog\ProviderRegistry;
use App\Catalog\ProviderTurns;
use App\Jobs\Concerns\CarriesTaskRun;
use App\Jobs\Concerns\RunsAsTask;
use App\Models\TaskRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The daily sweep over every followed person, or every followed company and
 * network: each goes through SyncCreatorTitles. Also the retry channel for
 * the one-shot sync right after following someone.
 */
class RefreshFollowedCreators implements CarriesTaskRun, ShouldQueue
{
    use Dispatchable, Queueable, RunsAsTask;

    public int $timeout = 1800;

    public int $maxExceptions = self::BREAKS_ALLOWED;

    /** Slept through in one run: a third of its half hour, with the queue waiting behind it. */
    private const PATIENCE_SECONDS = 600;

    public function __construct(
        private readonly TaskRun $taskRun,
        private readonly CreatorTable $table,
    ) {}

    public static function queueTask(CreatorTable $table): void
    {
        self::dispatch(TaskRun::queueTask($table->sweepTask()->value), $table);
    }

    public function handle(Creators $creators, SyncCreatorTitles $sync, ProviderHealth $health, ProviderRegistry $providers): void
    {
        $this->taskRun->markStarted();

        $turns = new ProviderTurns($health, self::PATIENCE_SECONDS);
        $checked = 0;
        $created = 0;
        $removed = 0;
        $errors = [];

        foreach ($creators->followed($this->table) as $creator) {
            if ($turns->skips($creator->provider)) {
                continue;
            }

            $result = $sync->execute($creator, $turns);
            $created += $result->created;
            $removed += $result->removed;
            $errors = [...$errors, ...$result->errors];
            $checked += $result->read ? 1 : 0;
        }

        $counts = ['checked' => $checked, 'created' => $created, 'removed' => $removed];
        $this->taskRun->markSuccess(
            match ($this->table) {
                CreatorTable::People => __('tasks.summary_followed_people', $counts),
                CreatorTable::Companies => __('tasks.summary_followed_companies', $counts),
            },
            [...$errors, ...$turns->lines($providers)],
        );
    }
}
