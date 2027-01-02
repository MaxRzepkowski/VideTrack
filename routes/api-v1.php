<?php

use App\Accounts\TokenAbility;
use App\Catalog\Creators\CreatorKind;
use App\Catalog\Creators\CreatorRef;
use App\Catalog\MediaRef;
use App\Http\Controllers\Api\V1\ArchivedTitleController;
use App\Http\Controllers\Api\V1\AttemptController;
use App\Http\Controllers\Api\V1\CalendarController;
use App\Http\Controllers\Api\V1\CollectionController;
use App\Http\Controllers\Api\V1\CountdownController;
use App\Http\Controllers\Api\V1\CreatorCreditsController;
use App\Http\Controllers\Api\V1\CreatorFollowController;
use App\Http\Controllers\Api\V1\CreatorListsController;
use App\Http\Controllers\Api\V1\DiscoverController;
use App\Http\Controllers\Api\V1\EarlierEpisodesController;
use App\Http\Controllers\Api\V1\EventVisibilityController;
use App\Http\Controllers\Api\V1\LibraryController;
use App\Http\Controllers\Api\V1\ListController;
use App\Http\Controllers\Api\V1\ListItemController;
use App\Http\Controllers\Api\V1\LookupController;
use App\Http\Controllers\Api\V1\LookupIdsController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\MediaController;
use App\Http\Controllers\Api\V1\MediaFollowController;
use App\Http\Controllers\Api\V1\MediaHistoryController;
use App\Http\Controllers\Api\V1\MediaStateController;
use App\Http\Controllers\Api\V1\MovePartHistoryController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PlayController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\StatisticsController;
use App\Http\Controllers\Api\V1\SuggestionController;
use App\Http\Controllers\Api\V1\TitleListController;
use App\Http\Controllers\Api\V1\UpNextController;
use App\Http\Controllers\Api\V1\WatchCycleController;
use App\Http\Middleware\ThrottlePerTitle;
use App\Http\Requests\Api\V1\AddListItemsRequest;
use App\Http\Requests\Api\V1\LookupIdsRequest;
use App\Http\Requests\Api\V1\LookupTitlesRequest;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
|
| One surface, two doors: `api/v1` for scripts and other clients (a bearer
| token), and `ui/v1` for VideTrack's own pages (the
| browser session, CSRF). The routes, rules and answers are the same — the
| web app is one more client of this API, not a twin of it.
|
| The contract, for every route:
| - answers are camelCase, like the props the pages receive; request fields
|   are snake_case, like the forms the pages send;
| - the answer is always under `data` — a resource or a list of them —
|   with `meta` beside it where there is something to count or page;
| - a position carries the user's state as its `state` field; a write that
|   changes a position answers with it and adds `states`, every state the
|   write touched ("type:ref" => state: the position and the containers
|   above it), so a client holding any of them is current without asking;
| - timestamps are ISO 8601 instants, dates are plain YYYY-MM-DD.
|
| Refs can contain colons ("1399:1:1"): a legal path character (RFC 3986),
| so they travel in the path like any other resource id.
|
*/

Route::middleware('abilities:'.TokenAbility::Read->value)->group(function () {
    Route::get('me', MeController::class)->name('me');
    // The reads that fan out to a provider share the pages' provider budget.
    // A lookup searches once per title, so it has a budget of its own, as
    // many searches a minute, charged per title.
    Route::get('search', SearchController::class)->middleware('throttle:providers')->name('search');
    // A read with a body: the titles do not fit a query string.
    Route::post('lookup', LookupController::class)->middleware(ThrottlePerTitle::using('titles', LookupTitlesRequest::MAX_TITLES, 'title-lookups'))->name('lookup');
    // Ids in place of names: each may be a question to its catalog, so charged per id, on a budget of its
    // own. What an id was found to name is remembered for the next asking, so not a GET.
    Route::post('lookup/ids', LookupIdsController::class)->middleware(ThrottlePerTitle::using('ids', LookupIdsRequest::MAX_IDS, 'id-lookups'))->name('lookup.ids');
    Route::get('discover/{type}', DiscoverController::class)->middleware('throttle:providers')->whereAlpha('type')->name('discover');
    Route::get('library', LibraryController::class)->name('library');
    Route::get('library/archived', ArchivedTitleController::class)->name('library.archived');
    Route::get('calendar', CalendarController::class)->name('calendar');
    Route::get('countdowns', CountdownController::class)->name('countdowns');
    Route::get('up-next', UpNextController::class)->name('up-next');
    Route::get('suggestions', [SuggestionController::class, 'index'])->name('suggestions.index');
    Route::get('suggestions/{shelf}', [SuggestionController::class, 'show'])->where('shelf', '[a-z0-9-]+')->name('suggestions.show');
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('statistics', [StatisticsController::class, 'index'])->name('statistics.index');
    Route::get('statistics/{section}', [StatisticsController::class, 'show'])->name('statistics.show');

    Route::get('lists', [ListController::class, 'index'])->name('lists.index');
    Route::get('lists/{list}', [ListController::class, 'show'])->name('lists.show');

    Route::where(['ref' => MediaRef::PATTERN])->group(function () {
        Route::get('media/{type}/{ref}', [MediaController::class, 'show'])->middleware('throttle:providers')->name('media.show');
        Route::get('media/{type}/{ref}/credits', [MediaController::class, 'credits'])->middleware('throttle:providers')->name('media.credits.index');
        Route::get('media/{type}/{ref}/plays', [PlayController::class, 'index'])->name('media.plays.index');
        Route::get('media/{type}/{ref}/plays/earlier', EarlierEpisodesController::class)->middleware('throttle:providers')->name('media.plays.earlier');
        Route::get('media/{type}/{ref}/history', MediaHistoryController::class)->name('media.history.index');
        Route::get('media/{type}/{ref}/cycles', [WatchCycleController::class, 'index'])->name('media.cycles.index');
    });

    Route::get('collections/{provider}/{ref}', CollectionController::class)->middleware('throttle:providers')
        ->whereAlphaNumeric('provider')->where('ref', CreatorRef::COLLECTION_REF)->name('collections.show');

    Route::where(['provider' => '[a-zA-Z0-9]+', 'ref' => '[0-9]+'])->group(function () {
        Route::get('people/{provider}/{ref}/lists', [CreatorListsController::class, 'show'])
            ->defaults('kind', 'person')->name('people.lists.show');
        Route::get('companies/{provider}/{ref}/lists', [CreatorListsController::class, 'show'])
            ->defaults('kind', 'company')->name('companies.lists.show');
        Route::get('networks/{provider}/{ref}/lists', [CreatorListsController::class, 'show'])
            ->defaults('kind', 'network')->name('networks.lists.show');

        Route::middleware('throttle:providers')->group(function () {
            Route::get('people/{provider}/{ref}/credits', CreatorCreditsController::class)
                ->defaults('kind', 'person')->name('people.credits.index');
            Route::get('companies/{provider}/{ref}/credits', CreatorCreditsController::class)
                ->defaults('kind', 'company')->name('companies.credits.index');
            Route::get('networks/{provider}/{ref}/credits', CreatorCreditsController::class)
                ->defaults('kind', 'network')->name('networks.credits.index');
        });
    });
});

Route::middleware('abilities:'.TokenAbility::Write->value)->group(function () {
    Route::where(['ref' => MediaRef::PATTERN])->group(function () {
        Route::post('media/{type}/{ref}/plays', [PlayController::class, 'store'])->name('media.plays.store');
        Route::delete('media/{type}/{ref}/plays', [PlayController::class, 'destroy'])->name('media.plays.destroy');
        Route::post('media/{type}/{ref}/history/moves', MovePartHistoryController::class)->name('media.history.moves.store');

        Route::post('media/{type}/{ref}/cycles', [WatchCycleController::class, 'store'])->name('media.cycles.store');
        Route::delete('media/{type}/{ref}/cycles', [WatchCycleController::class, 'destroy'])->name('media.cycles.destroy');
        Route::post('media/{type}/{ref}/attempts', [AttemptController::class, 'store'])->name('media.attempts.store');

        Route::put('media/{type}/{ref}/rating', [MediaStateController::class, 'rate'])->name('media.rating.update');
        Route::delete('media/{type}/{ref}/rating', [MediaStateController::class, 'removeRating'])->name('media.rating.destroy');
        Route::put('media/{type}/{ref}/status', [MediaStateController::class, 'status'])->name('media.status.update');
        Route::put('media/{type}/{ref}/progress', [MediaStateController::class, 'progress'])->name('media.progress.update');
        Route::put('media/{type}/{ref}/favorite', [MediaStateController::class, 'favorite'])->name('media.favorite.update');
        Route::put('media/{type}/{ref}/lists', [MediaStateController::class, 'lists'])->name('media.lists.update');
        Route::put('media/{type}/{ref}/lists/{list}', [TitleListController::class, 'add'])->name('media.lists.attach');
        Route::delete('media/{type}/{ref}/lists/{list}', [TitleListController::class, 'remove'])->name('media.lists.detach');
        Route::put('media/{type}/{ref}/follow', [MediaFollowController::class, 'update'])->name('media.follow.update');
    });

    // One history entry, addressed by its own id.
    Route::patch('plays/{play}', [PlayController::class, 'update'])->name('plays.update');
    Route::delete('plays/{play}', [PlayController::class, 'destroyOne'])->name('plays.destroy');

    Route::where(['provider' => '[a-zA-Z0-9]+', 'ref' => '[0-9]+'])->group(function () {
        Route::put('people/{provider}/{ref}/follow', [CreatorFollowController::class, 'update'])
            ->defaults('kind', 'person')->name('people.follow.update');
        Route::put('companies/{provider}/{ref}/follow', [CreatorFollowController::class, 'update'])
            ->defaults('kind', 'company')->name('companies.follow.update');
        Route::put('networks/{provider}/{ref}/follow', [CreatorFollowController::class, 'update'])
            ->defaults('kind', 'network')->name('networks.follow.update');

        Route::put('people/{provider}/{ref}/lists', [CreatorListsController::class, 'update'])
            ->defaults('kind', 'person')->name('people.lists.update');
        Route::put('companies/{provider}/{ref}/lists', [CreatorListsController::class, 'update'])
            ->defaults('kind', 'company')->name('companies.lists.update');
        Route::put('networks/{provider}/{ref}/lists', [CreatorListsController::class, 'update'])
            ->defaults('kind', 'network')->name('networks.lists.update');

        Route::put('people/{provider}/{ref}/lists/{list}', [CreatorListsController::class, 'add'])
            ->defaults('kind', CreatorKind::Person->value)->name('people.lists.attach');
        Route::put('companies/{provider}/{ref}/lists/{list}', [CreatorListsController::class, 'add'])
            ->defaults('kind', CreatorKind::Company->value)->name('companies.lists.attach');
        Route::put('networks/{provider}/{ref}/lists/{list}', [CreatorListsController::class, 'add'])
            ->defaults('kind', CreatorKind::Network->value)->name('networks.lists.attach');
    });

    Route::put('collections/{provider}/{ref}/follow', [CreatorFollowController::class, 'collection'])
        ->whereAlphaNumeric('provider')->where('ref', CreatorRef::COLLECTION_REF)->name('collections.follow.update');

    Route::where(['provider' => '[a-zA-Z0-9]+', 'ref' => '[0-9]+'])->group(function () {
        Route::put('events/{provider}/{ref}/hidden', [EventVisibilityController::class, 'hide'])->name('events.hidden.update');
        Route::delete('events/{provider}/{ref}/hidden', [EventVisibilityController::class, 'show'])->name('events.hidden.destroy');
    });

    Route::post('lists', [ListController::class, 'store'])->name('lists.store');
    Route::put('lists/order', [ListController::class, 'reorder'])->name('lists.reorder');
    Route::patch('lists/{list}', [ListController::class, 'update'])->name('lists.update');
    Route::post('lists/{list}/duplicate', [ListController::class, 'duplicate'])->name('lists.duplicate');
    Route::post('lists/{list}/items', [ListItemController::class, 'store'])
        ->middleware(ThrottlePerTitle::using('items', AddListItemsRequest::MAX_ITEMS, 'list-additions'))->name('lists.items.store');
    Route::put('lists/{list}/items/order', [ListItemController::class, 'reorder'])->name('lists.items.reorder');
    Route::put('lists/{list}/items/{item}/position', [ListItemController::class, 'move'])
        ->scopeBindings()->name('lists.items.move');
    Route::delete('lists/{list}', [ListController::class, 'destroy'])->name('lists.destroy');
    Route::delete('lists/{list}/items/{item}', [ListItemController::class, 'destroy'])
        ->scopeBindings()->name('lists.items.destroy');

    Route::patch('notifications/{notification}', [NotificationController::class, 'read'])
        ->whereUuid('notification')->name('notifications.read');
    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
});
