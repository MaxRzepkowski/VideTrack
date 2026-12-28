<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Media\BuildArchivedTitles;
use App\Http\Controllers\Controller;
use App\Http\Data\ArchivedTitle;
use App\Http\Data\EpisodeChoice;
use App\Http\Resources\Api\V1\ApiCollection;
use App\Http\Resources\Api\V1\ArchivedTitleResource;
use App\Library\LibraryStates;
use App\Models\User;
use App\Support\JsonMap;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

class ArchivedTitleController extends Controller
{
    /** Your archived titles and parts, with episode destinations grouped by show in meta.choices. */
    public function __invoke(#[CurrentUser] User $viewer, BuildArchivedTitles $archived, LibraryStates $states): JsonResponse
    {
        $archive = $archived->execute($viewer);
        $items = [...$archive['titles'], ...$archive['parts']];
        $resolved = $states->resolve($viewer, array_map(fn (ArchivedTitle $item) => $item->media, $items));

        return (new ApiCollection(array_map(fn (ArchivedTitle $item) => new ArchivedTitleResource($item, $resolved), $items), ArchivedTitleResource::class))
            ->additional(['meta' => [
                /** @var array<string, list<EpisodeChoice>> */
                'choices' => JsonMap::of($archive['choices']),
            ]])->response();
    }
}
