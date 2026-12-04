<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Media\ResolveCollection;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\CollectionResource;
use App\Library\LibraryStates;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

/**
 * A collection's parts with the user's state: "every Harry Potter film, which
 * have I seen" in one read. Read from its provider, unlike the collection's
 * page, which keeps a list of it.
 */
class CollectionController extends Controller
{
    public function __invoke(#[CurrentUser] User $viewer, Request $request, ResolveCollection $collections, LibraryStates $states, string $provider, string $ref): JsonResponse
    {
        $collection = $collections->execute($provider, $ref, App::getLocale());

        return response()->json([
            'data' => (new CollectionResource($collection, $provider, $states->resolve($viewer, $collection->parts)))->resolve($request),
        ]);
    }
}
