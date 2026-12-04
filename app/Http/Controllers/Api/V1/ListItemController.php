<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Library\AddTitlesToList;
use App\Actions\Library\MoveListItem;
use App\Actions\Library\RemoveListItem;
use App\Actions\Library\ReorderListItems;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AddListItemsRequest;
use App\Http\Requests\Api\V1\MoveListItemRequest;
use App\Http\Requests\Api\V1\ReorderListItemsRequest;
use App\Http\Responses\ListAdditionsWritten;
use App\Http\Responses\ListAdditionWrites;
use App\Models\ListItem;
use App\Models\MediaList;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/** What is on one of the user's lists: adding to it, taking off it, and its order. */
class ListItemController extends Controller
{
    /** Many titles onto the end of the list in one call, in the order given. */
    public function store(
        #[CurrentUser] User $viewer,
        AddListItemsRequest $request,
        MediaList $list,
        AddTitlesToList $add,
        ListAdditionWrites $written,
    ): ListAdditionsWritten {
        Gate::authorize('update', $list);

        return $written->of($viewer, $list, $add->execute($viewer, $list, $request->positions(), App::getLocale()));
    }

    public function destroy(MediaList $list, ListItem $item, RemoveListItem $remove): Response
    {
        Gate::authorize('update', $list);

        $remove->execute($list, $item);

        return response()->noContent();
    }

    /** A list's positions in the order given, numbered 1..n; ids of other lists are ignored. */
    public function reorder(ReorderListItemsRequest $request, MediaList $list, ReorderListItems $reorder): Response
    {
        Gate::authorize('update', $list);

        $reorder->execute($list, $request->itemIds());

        return response()->noContent();
    }

    /** One position to a place in the manual order, 1 being the first: how a page of a long list is rearranged. */
    public function move(MoveListItemRequest $request, MediaList $list, ListItem $item, MoveListItem $move): Response
    {
        Gate::authorize('update', $list);

        $move->execute($list, $item, $request->position());

        return response()->noContent();
    }
}
