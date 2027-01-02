<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Library\DeletePlay;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\UnmarkWatched;
use App\Actions\Library\UpdatePlay;
use App\Actions\Media\MarkNextPart;
use App\Actions\Media\PrepareHistoryItem;
use App\Catalog\TitleStore;
use App\Exceptions\NothingToTakeOff;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\DestroyPlaysRequest;
use App\Http\Requests\Api\V1\MediaRequest;
use App\Http\Requests\Api\V1\StorePlaysRequest;
use App\Http\Requests\Api\V1\UpdatePlayRequest;
use App\Http\Resources\Api\V1\PlayResource;
use App\Http\Responses\PositionWrites;
use App\Http\Responses\PositionWritten;
use App\Library\AffectedStates;
use App\Library\IssueReadings;
use App\Models\Play;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** The user's history for one position. Reading it never needs the provider. */
class PlayController extends Controller
{
    /**
     * Every viewing / playthrough of the position, newest first.
     *
     * @return AnonymousResourceCollection<int, PlayResource>
     */
    public function index(#[CurrentUser] User $viewer, MediaRequest $request): AnonymousResourceCollection
    {
        $item = $request->storedItem();

        $plays = $item === null
            ? collect()
            : Play::query()
                ->historyOf($viewer, $item)
                ->with('watchCycle:id,number')
                ->get(['id', 'watch_cycle_id', 'watched_at', 'date_precision', 'outcome', 'amount', 'source']);

        return PlayResource::collection($plays);
    }

    /**
     * Logs a completion. A container settles every unwatched aired descendant.
     * An episode sent with `mark_earlier`, the first entry in its show, takes
     * along every aired one before it. `meta.created` says how many entries
     * that turned out to be. The server resolves `next_episode` and
     * `next_issue` at write time.
     */
    public function store(
        #[CurrentUser] User $viewer,
        StorePlaysRequest $request,
        TitleStore $persist,
        MarkWatched $mark,
        MarkNextPart $nextPart,
        IssueReadings $readings,
        PositionWrites $written,
    ): PositionWritten {
        $item = $persist->persist($request->mediaType(), $request->mediaRef(), App::getLocale());

        if ($request->boolean('next_issue') || $request->nextEpisode()) {
            $issue = $request->boolean('next_issue');
            $item = $nextPart->execute($viewer, $item, $request->watchedAt()) ?? throw ValidationException::withMessages($issue
                ? ['next_issue' => __('media.no_next_issue')]
                : ['next_episode' => __('common.this_title_has_no_episode_to')]);

            return $written->of($viewer, $item, ['created' => 1], 201);
        }

        if ($request->boolean('ask_earlier') && ($gap = $readings->prepareOpeningGap($viewer, $item)) > 0) {
            return $written->of($viewer, $item, ['earlierIssues' => $gap], 409);
        }

        $created = $mark->execute(
            $viewer,
            $item,
            $request->watchedAt(),
            $request->amount(),
            $request->attemptPolicy(),
            $request->earlierParts(),
        );

        return $written->of($viewer, $item, ['created' => $created], 201);
    }

    /** Clear the active cycle down the hierarchy. For a single viewing use DELETE /plays/{play}. */
    public function destroy(
        #[CurrentUser] User $viewer,
        DestroyPlaysRequest $request,
        PrepareHistoryItem $prepare,
        UnmarkWatched $unmark,
        PositionWrites $written,
    ): PositionWritten {
        // Only a single undated issue may need its old counter resolved.
        $item = ($request->isIssue()
            ? $prepare->execute($viewer, $request->mediaType(), $request->mediaRef())
            : $request->storedItem()) ?? throw new NothingToTakeOff('No title for this type and ref.');

        $deleted = $unmark->execute($viewer, $item, expectedCycle: $request->expectedCycle());

        return $written->of($viewer, $item, ['deleted' => $deleted]);
    }

    /**
     * Corrects the date of one play, its recorded cost (games: post-game
     * content played after completing), or both. Answers with the play and
     * the states it moved.
     */
    public function update(
        #[CurrentUser] User $viewer,
        UpdatePlayRequest $request,
        Play $play,
        UpdatePlay $update,
        AffectedStates $affected,
    ): JsonResponse {
        $update->execute($viewer, $play, $request->correction());

        return response()->json([
            'data' => new PlayResource($play->refresh()),
            'states' => $affected->of($viewer, $play->mediaItem),
        ]);
    }

    /** Removes one viewing and returns its updated position. */
    public function destroyOne(
        #[CurrentUser] User $viewer,
        Play $play,
        DeletePlay $delete,
        PositionWrites $written,
    ): PositionWritten {
        Gate::authorize('delete', $play);

        $item = $play->mediaItem;

        $delete->execute($viewer, $play);

        return $written->of($viewer, $item, ['deleted' => 1]);
    }
}
