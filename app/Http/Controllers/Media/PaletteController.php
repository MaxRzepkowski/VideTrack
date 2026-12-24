<?php

namespace App\Http\Controllers\Media;

use App\Actions\Media\SearchLibrary;
use App\Actions\Media\SearchLists;
use App\Http\Controllers\Controller;
use App\Http\Data\PaletteAnswer;
use App\Http\Requests\Media\SearchRequest;
use App\Library\RecentViews;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

/**
 * What the command palette shows, as plain JSON. Not a partial reload of the
 * search page: the palette opens over *any* page, and a partial reload swaps
 * the props of the page underneath it. Fetched with `fetch`, never with
 * `router` — an Inertia visit would repaint whatever the user was reading.
 *
 * No provider is ever called from here: the palette reads the local library, so it answers in milliseconds and never depends on
 * a third party being up; searching for something new is the search page's job.
 */
class PaletteController extends Controller
{
    /** Every group stays short enough to scan without scrolling the overlay. */
    public const LIMIT = 8;

    public function __invoke(#[CurrentUser] User $viewer, SearchRequest $request, SearchLibrary $library, SearchLists $lists, RecentViews $recentViews): JsonResponse
    {
        $query = $request->term();

        // An empty palette is a dead end, so it opens on the history instead.
        if ($query === '') {
            return response()->json(new PaletteAnswer(recent: $recentViews->recent($viewer, limit: self::LIMIT)));
        }

        return response()->json(new PaletteAnswer(
            results: $library->execute($viewer, $query, self::LIMIT),
            lists: $lists->execute($viewer, $query, self::LIMIT),
        ));
    }
}
