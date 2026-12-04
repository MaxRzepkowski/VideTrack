<?php

namespace App\Http\Controllers\Media;

use App\Actions\Media\BuildListPage;
use App\Actions\Media\BuildListStatistics;
use App\Actions\Media\MaterializeCollection;
use App\Http\Controllers\Controller;
use App\Http\Requests\Lists\ListPageRequest;
use App\Library\Data\ListStatisticsData;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Support\Facades\App;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A provider collection's page, at an address of the provider's own: its
 * system list is materialized on the first visit and shown as any list is.
 */
class CollectionController extends Controller
{
    public function __invoke(#[CurrentUser] User $viewer, ListPageRequest $request, MaterializeCollection $materialize, BuildListPage $page, BuildListStatistics $statistics, string $provider, string $ref): Response
    {
        $list = $materialize->execute($provider, $ref, App::getLocale());

        return Inertia::render('lists/ListDetails', [
            ...$page->execute($viewer, $list, $request->listBrowse(), $request->page()),
            // Over every position, so it costs what the list is long: after the page.
            'stats' => Inertia::defer(fn (): ListStatisticsData => $statistics->execute($viewer, $list)),
        ]);
    }
}
