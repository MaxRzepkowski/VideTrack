<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Media\BuildCreatorCredits;
use App\Catalog\Creators\CreatorRef;
use App\Catalog\Data\CreditedTitle;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CreatorCreditsRequest;
use App\Http\Resources\Api\V1\ApiCollection;
use App\Http\Resources\Api\V1\CreditedTitleResource;
use App\Library\LibraryStates;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\App;

/**
 * The titles of a person, a company or a network — the route says which —
 * each once, with the user's state: "everything by this studio I have not
 * seen" in one read. The catalog answers, as on the creator's page.
 */
class CreatorCreditsController extends Controller
{
    public function __invoke(
        #[CurrentUser] User $viewer,
        CreatorCreditsRequest $request,
        BuildCreatorCredits $build,
        LibraryStates $states,
        string $provider,
        string $ref,
    ): JsonResponse {
        $creator = new CreatorRef($request->kind(), $provider, $ref);
        $credits = $build->execute($creator, $request->page(), $request->filters(), App::getLocale(), $viewer->preferences->matureContent())
            ?? abort(404);
        $resolved = $states->resolve($viewer, array_map(fn (CreditedTitle $title) => $title->media, $credits->titles));

        return (new ApiCollection(
            array_map(fn (CreditedTitle $title): CreditedTitleResource => new CreditedTitleResource($title, $resolved[$title->media->key()]), $credits->titles),
            CreditedTitleResource::class,
        ))->additional(['meta' => [
            'creator' => ['kind' => $creator->kind->value, 'provider' => $provider, 'ref' => $ref, 'name' => $credits->name],
            'page' => $request->page(),
            /** @var bool */
            'hasMore' => $credits->hasMore,
            /** @var bool */
            'fromLibrary' => $credits->fromLibrary,
        ]])->response($request);
    }
}
