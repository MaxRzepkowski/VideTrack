<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Media\FindTitlesByIds;
use App\Catalog\Data\IdLookup;
use App\Catalog\Data\MediaSummary;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LookupIdsRequest;
use App\Http\Resources\Api\V1\ApiCollection;
use App\Http\Resources\Api\V1\IdLookupResource;
use App\Library\LibraryStates;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\App;

/**
 * Which titles do these ids name? An IMDb list, Wikidata items or a
 * catalogue's own ids in one call, each answered with its card, the user's
 * state and every id the title goes by.
 */
class LookupIdsController extends Controller
{
    public function __invoke(#[CurrentUser] User $viewer, LookupIdsRequest $request, FindTitlesByIds $find, LibraryStates $states): JsonResponse
    {
        $lookups = $find->execute($viewer, $request->queries(), App::getLocale());
        $matches = array_values(array_filter(array_map(fn (IdLookup $lookup): ?MediaSummary => $lookup->match, $lookups)));
        $resolved = $states->resolve($viewer, $matches);

        return (new ApiCollection(
            array_map(fn (IdLookup $lookup): IdLookupResource => new IdLookupResource($lookup, $lookup->match === null ? null : $resolved[$lookup->match->key()]), $lookups),
            IdLookupResource::class,
        ))->response($request);
    }
}
