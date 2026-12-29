<?php

namespace App\Http\Responses;

use App\Actions\Media\ResolveEventsShowing;
use App\Actions\Media\ResolveIssuePage;
use App\Actions\Media\ResolveNowPlaying;
use App\Actions\Media\ResolveRelatedTitles;
use App\Actions\Media\ResolveTitleCollection;
use App\Actions\Media\ResolveTitleDetails;
use App\Catalog\Contracts\SupportsEvents;
use App\Catalog\Contracts\SupportsIssues;
use App\Catalog\Contracts\SupportsSimilarTitles;
use App\Catalog\Data\CollectionBannerData;
use App\Catalog\Data\IssuePage;
use App\Catalog\MediaRef;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderCalls;
use App\Catalog\ProviderRegistry;
use App\Catalog\Relations\TieRules;
use App\Http\Data\IssueRange;
use App\Http\Requests\Media\TitleDetailsRequest;
use App\Library\Data\PlayingEntry;
use App\Library\LibraryStates;
use App\Library\RecentViews;
use App\Models\User;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\ResponseFactory;

/**
 * A book, game, manga or comic. Each type has its own page component,
 * `media/{Type}Details`, which reads the details under the type's name.
 */
final readonly class TitlePage
{
    public function __construct(
        private ResolveIssuePage $issues,
        private ResolveNowPlaying $playing,
        private MediaTypeRegistry $types,
        private ProviderRegistry $providers,
        private ResolveTitleDetails $resolve,
        private ResolveTitleCollection $titleCollection,
        private ResolveEventsShowing $eventsShowing,
        private LibraryStates $states,
        private RecentViews $recentViews,
        private TieRules $tieRules,
        private ResolveRelatedTitles $relatedTitles,
        private ResponseFactory $inertia,
    ) {}

    public function render(User $viewer, TitleDetailsRequest $request, string $type, string $ref, ?IssueRange $loaded = null): Response
    {
        abort_unless($this->types->has($type) && MediaRef::holds($ref), 404);
        $definition = $this->types->get($type);
        abort_unless($definition->isRoot() && ($definition->childType === null || $definition->hasIssues()), 404);

        $title = $this->resolve->execute($viewer, $type, $ref, App::getLocale());
        $details = $title->details;

        $this->recentViews->record($viewer, $details->summary);

        $provider = $this->providers->forType($definition);
        $related = $this->relatedTitles->execute($details);

        $props = [
            $type => $details,
            'fromLibrary' => $title->fromLibrary,
            'removedAtSource' => $title->removedAtSource,
            // The titles its provider ties to it with the details (a manga's sequel).
            'relatedTitles' => $this->tieRules->fromProvider($details->ties),
            // Its works in other media, as the background task stored them.
            'otherMedia' => $related->otherMedia,
            // The series or saga the title belongs to, where its provider curates one;
            // from the library alone the provider is not asked.
            'collection' => $title->fromLibrary
                ? null
                : fn (): ?CollectionBannerData => $this->titleCollection->execute($provider, $details, App::getLocale()),
            'recentlyViewed' => fn (): array => $this->recentViews->recent($viewer, except: $details->summary),
            'userStates' => fn (): array => [...$this->states->resolveForDetails($viewer, $details), ...$this->states->resolve($viewer, $related->cards())],
        ];

        if ($definition->hasIssues() && $provider instanceof SupportsIssues) {
            $range = fn (): IssueRange => $loaded ?? once(fn () => $this->issues->execute($provider, $title, ...$request->issueQuery()));
            $props['issuePage'] = fn (): ?IssuePage => $range()->page;
            $reading = fn (): ?PlayingEntry => once(function () use ($range, $viewer, $details): ?PlayingEntry {
                // A gallery response can update the issue's publication date.
                return $this->playing->execute($viewer, $details->summary, $range()->index)[0] ?? null;
            });
            $props['readingEntry'] = $reading;
            $props['userStates'] = fn (): array => $this->states->forIssues($viewer, $details->summary, [
                ...$details->cards(), ...$related->cards(), ...($range()->page->cards ?? []),
            ], $range()->index, $reading());
        }

        // Every event that showed it (a game at Summer Game Fest), long past ones
        // too, so only its provider knows them: asked after the page is drawn,
        // and only of a provider that lists events at all.
        if ($provider instanceof SupportsEvents && ! $title->fromLibrary) {
            $props['shownAt'] = Inertia::defer(fn (): array => $this->eventsShowing->execute($provider, $details->summary->ref));
        }

        // Titles like this one, where the provider names them apart from the
        // details (a second request): asked after the page is drawn. Their cards
        // carry the action bar, but `userStates` resolves before they are known,
        // so their share arrives with them; `once` keeps it to one ask.
        if ($provider instanceof SupportsSimilarTitles && ! $title->fromLibrary) {
            $similar = fn (): array => once(fn (): array => (new ProviderCalls)->attempt(fn (): array => $provider->similarTo($type, $ref, App::getLocale()), []));
            $props['similar'] = Inertia::defer($similar);
            $props['deferredUserStates'] = Inertia::defer(fn (): array => $this->states->resolve($viewer, $similar()));
        }

        $page = clone $this->inertia;
        if ($loaded !== null) {
            $page->resolveUrlUsing(fn (): string => route('title.details', ['type' => $type, 'ref' => $ref, ...$request->location()], absolute: false));
        }

        return $page->render('media/'.Str::studly($type).'Details', $props);
    }
}
