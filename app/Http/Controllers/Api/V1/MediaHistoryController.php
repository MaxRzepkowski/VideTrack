<?php

namespace App\Http\Controllers\Api\V1;

use App\Catalog\MediaItemSummaries;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\MediaHistoryRequest;
use App\Http\Resources\Api\V1\HistoryEntryResource;
use App\Library\LibraryStates;
use App\Library\PositionHistoryQuery;
use App\Models\Play;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Everything the user logged on a position and under it — a show's or a
 * season's episodes with them, each card with the user's state. `plays`
 * stays the history of the position alone, the entries a client edits there.
 */
class MediaHistoryController extends Controller
{
    /**
     * @return AnonymousResourceCollection<int, HistoryEntryResource>
     */
    public function __invoke(#[CurrentUser] User $viewer, MediaHistoryRequest $request, PositionHistoryQuery $history, MediaItemSummaries $cards, LibraryStates $states): AnonymousResourceCollection
    {
        $item = $request->storedItem();

        // A position nobody touched has no history, which is not an error.
        if ($item === null) {
            return HistoryEntryResource::collection((new LengthAwarePaginator([], 0, $request->perPage()))
                ->withPath($request->url())->appends($request->query()));
        }

        $page = $history->of($viewer, $item)
            ->paginate($request->perPage())
            ->withQueryString();
        $summaries = $page->getCollection()->map(fn (Play $play) => $cards->inContext($play->mediaItem))->all();
        $resolved = $states->resolve($viewer, $summaries);

        return HistoryEntryResource::collection($page->through(
            fn (Play $play, int $index) => new HistoryEntryResource($play, $summaries[$index], $resolved),
        ));
    }
}
