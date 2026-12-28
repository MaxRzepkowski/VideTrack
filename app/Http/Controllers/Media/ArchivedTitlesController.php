<?php

namespace App\Http\Controllers\Media;

use App\Actions\Media\BuildArchivedTitles;
use App\Http\Controllers\Controller;
use App\Http\Data\ArchivedTitle;
use App\Library\LibraryStates;
use App\Models\User;
use App\Support\JsonMap;
use Illuminate\Container\Attributes\CurrentUser;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Archive entries of the viewer's library. Deliberately not linked from the
 * navigation: the "no longer available" notification and Discord link here,
 * otherwise it is reached by its address.
 */
class ArchivedTitlesController extends Controller
{
    public function __invoke(#[CurrentUser] User $viewer, BuildArchivedTitles $archived, LibraryStates $states): Response
    {
        $archive = $archived->execute($viewer);
        $summaries = array_map(fn (ArchivedTitle $item) => $item->media, [...$archive['titles'], ...$archive['parts']]);

        return Inertia::render('media/ArchivedTitles', [
            'titles' => $archive['titles'],
            'parts' => $archive['parts'],
            'choices' => JsonMap::of($archive['choices']),
            'userStates' => $states->resolve($viewer, $summaries),
        ]);
    }
}
