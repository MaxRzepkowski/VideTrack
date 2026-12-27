<?php

namespace App\Actions\Media;

use App\Catalog\Creators\CompanyRecords;
use App\Catalog\Creators\CreatorRefreshResult;
use App\Catalog\Creators\Creators;
use App\Catalog\Creators\CreditRecords;
use App\Catalog\Creators\PersonRecords;
use App\Catalog\Creators\UnknownCreator;
use App\Catalog\ProviderBusy;
use App\Catalog\ProviderHealth;
use App\Catalog\ProviderRegistry;
use App\Catalog\ProviderTurns;
use App\Models\Company;
use App\Models\Follow;
use App\Models\ListItem;
use App\Models\Person;
use App\Support\ExternalServiceException;
use App\Support\NotFoundAtService;
use App\Tasks\ProgressReporter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Asks the providers about the stored people and companies again.
 *
 * Scope:
 *  - every company row, because a company only exists here after someone
 *    followed it or put it on a list — there are no incidental ones;
 *  - people someone attached to (a follow, a list). The thousands of others
 *    come from credits and are rewritten from each title's own payload
 *    whenever its metadata refreshes ({@see CreditRecords}),
 *    so sweeping them would buy nothing for thousands of requests.
 *
 * A creator its provider no longer has, or whose provider is not configured
 * here, is noted and never deleted: follows and list entries hang off these
 * rows, and a 404 is as often a merge as a removal.
 */
final readonly class RefreshCreatorRecords
{
    /** Slept through in one pass: well within its hour, with the queue waiting behind it. */
    private const PATIENCE_SECONDS = 600;

    public function __construct(
        private PersonRecords $people,
        private CompanyRecords $companies,
        private Creators $creators,
        private ProviderHealth $health,
        private ProviderRegistry $providers,
    ) {}

    public function execute(string $locale, ProgressReporter $progress): CreatorRefreshResult
    {
        $turns = new ProviderTurns($this->health, self::PATIENCE_SECONDS);
        $rows = [...Company::query()->orderBy('id')->get(), ...$this->attachedPeople()];
        $total = count($rows);
        $refreshed = 0;
        $kept = [];
        $errors = [];

        foreach ($rows as $index => $creator) {
            if ($turns->skips($creator->provider)) {
                continue;
            }

            $label = "{$this->creators->kindOf($creator)->value}:{$creator->provider_ref} ({$creator->name})";

            try {
                $turns->ask($creator->provider, fn () => $this->refresh($creator, $locale));
                $refreshed++;
            } catch (ProviderBusy) {
                // Said by the turns, once for the provider.
            } catch (UnknownCreator) {
                $kept[] = __('tasks.note_provider_not_configured', ['title' => $label]);
            } catch (NotFoundAtService) {
                $kept[] = __('tasks.note_creator_kept', ['title' => $label]);
            } catch (ExternalServiceException $e) {
                $errors[] = "{$label}: {$e->wording()}";
            }

            $progress->report(fn (): string => __('tasks.progress_refreshing_creator', ['current' => $index + 1, 'total' => $total]));
        }

        return new CreatorRefreshResult($total, $refreshed, $kept, [...$errors, ...$turns->lines($this->providers)]);
    }

    private function refresh(Person|Company $creator, string $locale): void
    {
        $creator instanceof Person
            ? $this->people->refresh($creator, $locale)
            : $this->companies->refresh($creator, $locale);
    }

    /**
     * People a user reached for themselves: followed, or on a list.
     *
     * @return Collection<int, Person>
     */
    private function attachedPeople(): Collection
    {
        return Person::query()
            ->where(fn (Builder $query): Builder => $query
                ->whereIn('id', Follow::query()->whereNotNull('person_id')->select('person_id'))
                ->orWhereIn('id', ListItem::query()->whereNotNull('person_id')->select('person_id')))
            ->orderBy('id')
            ->get();
    }
}
