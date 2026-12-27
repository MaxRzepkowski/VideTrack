<?php

namespace App\Jobs;

use App\Accounts\LocalesInUse;
use App\Catalog\Contracts\SupportsTrending;
use App\Catalog\ProviderBusy;
use App\Catalog\ProviderHealth;
use App\Catalog\ProviderRegistry;
use App\Catalog\ProviderTurns;
use App\Jobs\Concerns\CarriesTaskRun;
use App\Jobs\Concerns\RunsAsTask;
use App\Models\TaskRun;
use App\Support\ExternalServiceException;
use App\Tasks\TaskName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Warms the provider cache behind the /discover trending sections
 * so first paint after cache expiry never waits on the
 * provider. One fetch per language somebody reads in.
 */
class PrefetchTrending implements CarriesTaskRun, ShouldQueue
{
    use Dispatchable, Queueable, RunsAsTask;

    // The worker's default, stated: the overlap lock lapses with it.
    public int $timeout = 60;

    public int $maxExceptions = self::BREAKS_ALLOWED;

    /** Slept through in one run: it has a minute in all, the fetching included. */
    private const PATIENCE_SECONDS = 10;

    public function __construct(private readonly TaskRun $taskRun) {}

    public static function queueTask(): void
    {
        self::dispatch(TaskRun::queueTask(TaskName::PrefetchTrending->value));
    }

    public function handle(ProviderRegistry $providers, LocalesInUse $localesInUse, ProviderHealth $health): void
    {
        $this->taskRun->markStarted();

        $supporting = $providers->allSupporting(SupportsTrending::class);

        if ($supporting === []) {
            $this->taskRun->markSuccess(__('tasks.summary_no_trending'));

            return;
        }

        // The languages somebody reads in; a page in another fetches its shelf when asked.
        $locales = $localesInUse->all();
        $turns = new ProviderTurns($health, self::PATIENCE_SECONDS);
        $fetched = 0;
        $errors = [];

        // One /discover trending row per provider — warm every provider so the
        // first paint of each row is instant.
        foreach ($supporting as $code => $provider) {
            foreach ($locales as $locale) {
                if ($turns->skips($code)) {
                    continue;
                }

                try {
                    $fetched += count($turns->ask($code, fn (): array => $provider->trending($locale)));
                } catch (ProviderBusy) {
                    // Said by the turns, once for the provider.
                } catch (ExternalServiceException $e) {
                    $errors[] = "{$code} {$locale}: {$e->wording()}";
                }
            }
        }

        $this->taskRun->markSuccess(
            __('tasks.summary_trending', ['titles' => $fetched, 'locales' => count($locales)]),
            [...$errors, ...$turns->lines($providers)],
        );
    }
}
