<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Media\ResolveEarlierEpisodes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\MediaRequest;
use App\Library\Data\EarlierRun;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\App;

/**
 * The aired episodes before one: what `mark_earlier` on its completion would
 * mark along with it. Null when there is none, when the show has any history
 * already, for a title that is no episode, and for an episode newer than its stored show.
 */
class EarlierEpisodesController extends Controller
{
    public function __invoke(#[CurrentUser] User $viewer, MediaRequest $request, ResolveEarlierEpisodes $earlier): JsonResponse
    {
        return response()->json([
            /** @var EarlierRun|null */
            'data' => $request->isEpisode() ? $earlier->execute($viewer, $request->mediaType(), $request->mediaRef(), App::getLocale()) : null,
        ]);
    }
}
