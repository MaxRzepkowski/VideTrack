<?php

namespace App\Http\Controllers\Media;

use App\Actions\Media\RefreshCollection;
use App\Actions\Media\RefreshComic;
use App\Actions\Media\RefreshCreator;
use App\Actions\Media\RefreshIssue;
use App\Actions\Media\RefreshTitle;
use App\Actions\Media\ResolveCollection;
use App\Catalog\Creators\CreatorKind;
use App\Catalog\Creators\CreatorPages;
use App\Catalog\Creators\CreatorRef;
use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderCacheContext;
use App\Catalog\TitleStore;
use App\Catalog\Wikidata\TitleItems;
use App\Http\Controllers\Controller;
use App\Http\Requests\Media\RefreshMediaRequest;
use App\Http\Responses\IssuePage;
use App\Http\Responses\TitlePage;
use App\Jobs\RefreshTitleTies;
use App\Models\User;
use App\Tracking\EpisodeTimes;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\App;
use Inertia\Response;

/**
 * On-demand refresh triggered from an entity page — the same provider fetch the
 * scheduled tasks run, but for a single target and with the response cache
 * bypassed (ProviderCacheContext) so the reload shows genuinely fresh data
 * instead of the day-long cached copy. Runs synchronously: a page reload after
 * back() re-renders with the updated content. What comes from slower sources
 * (air times, ties to other titles) is queued and shows a little later.
 */
class RefreshController extends Controller
{
    public function media(
        RefreshMediaRequest $request,
        ProviderCacheContext $cache,
        TitleStore $persist,
        Hierarchy $hierarchy,
        RefreshTitle $refresh,
        EpisodeTimes $episodeTimes,
        TitleItems $items,
        MediaTypeRegistry $types,
        RefreshIssue $issue,
        IssuePage $page,
        TitlePage $titles,
        RefreshComic $comic,
        #[CurrentUser] User $viewer,
    ): RedirectResponse|Response {
        if ($types->isIssue($request->mediaType())) {
            $ref = $cache->fresh(fn () => $issue->execute($types->get($request->mediaType()), $request->mediaRef(), App::getLocale()));

            [$volume, $id] = explode(':', $ref, 2);

            return $page->render($viewer, $volume, $id);
        }

        $type = $request->mediaType();
        if ($types->hasIssues($type)) {
            $ref = $request->mediaRef();
            $query = $request->gallery();
            $range = $cache->fresh(fn () => $comic->execute($types->get($type), $ref, App::getLocale(), $query->issueQuery()));

            return $titles->render($viewer, $query, $type, $ref, $range);
        }

        // Resolve the (already persisted) target, then climb to its root:
        // a refresh re-fetches the whole tree, so refreshing a season or
        // episode refreshes its show. The same refresh as the nightly one, so
        // what changed is told to whoever tracks the title either way.
        $item = $persist->persist($request->mediaType(), $request->mediaRef(), App::getLocale());

        $root = $hierarchy->rootOf($item);

        $cache->fresh(fn (): int => $refresh->execute($root, App::getLocale()));

        // What the title's page shows from other sources follows in the
        // background: a show's air times, asked for whatever the schedule did,
        // since a click is someone wanting them now, and the title's ties and
        // franchise.
        $episodeTimes->afterRefresh($root, scheduleChanged: true);

        if ($items->findable($root)) {
            RefreshTitleTies::dispatch($root->id);
        }

        return back();
    }

    public function collection(
        string $provider,
        string $ref,
        ProviderCacheContext $cache,
        ResolveCollection $collections,
        RefreshCollection $refresh,
    ): RedirectResponse {
        $cache->fresh(fn () => $refresh->execute($provider, $collections->execute($provider, $ref, App::getLocale()), App::getLocale()));

        return back();
    }

    /** A person, a studio / publisher or a network: the route says which. */
    public function creator(
        string $provider,
        string $ref,
        string $kind,
        ProviderCacheContext $cache,
        CreatorPages $pages,
        RefreshCreator $refresh,
    ): RedirectResponse {
        $creator = new CreatorRef(CreatorKind::from($kind), $provider, $ref);

        abort_unless($pages->serves($creator), 404);

        $cache->fresh(fn () => $refresh->execute($creator, App::getLocale()));

        return back();
    }
}
