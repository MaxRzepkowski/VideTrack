<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Library\DropAttempt;
use App\Actions\Library\LogProgress;
use App\Actions\Library\RateItem;
use App\Actions\Library\RemoveRating;
use App\Actions\Library\ResumeAttempt;
use App\Actions\Library\SetFavorite;
use App\Actions\Library\SetMediaStatus;
use App\Actions\Library\SyncListMembership;
use App\Actions\Media\PrepareHistoryItem;
use App\Catalog\TitleStore;
use App\Exceptions\CompletionChanged;
use App\Exceptions\NothingToTakeOff;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\MediaRequest;
use App\Http\Requests\Api\V1\UpdateFavoriteRequest;
use App\Http\Requests\Api\V1\UpdateListsRequest;
use App\Http\Requests\Api\V1\UpdateMediaStatusRequest;
use App\Http\Requests\Api\V1\UpdateProgressRequest;
use App\Http\Requests\Api\V1\UpdateRatingRequest;
use App\Http\Responses\PositionWrites;
use App\Http\Responses\PositionWritten;
use App\Library\LoggedSessions;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Support\Facades\App;

class MediaStateController extends Controller
{
    public function rate(
        #[CurrentUser] User $viewer,
        UpdateRatingRequest $request,
        TitleStore $persist,
        RateItem $rate,
        PositionWrites $written,
    ): PositionWritten {
        $item = $persist->persist($request->mediaType(), $request->mediaRef(), App::getLocale());

        $rate->execute($viewer, $item, (int) $request->integer('rating'));

        return $written->of($viewer, $item);
    }

    public function removeRating(
        #[CurrentUser] User $viewer,
        MediaRequest $request,
        RemoveRating $remove,
        PositionWrites $written,
    ): PositionWritten {
        $item = $request->storedItem() ?? throw new NothingToTakeOff('No title for this type and ref.');

        $remove->execute($viewer, $item);

        return $written->of($viewer, $item);
    }

    /**
     * Change the current attempt's status. Replacing a completion requires its latest `play_id`.
     * Repeating a drop on the same entry leaves it in place. Null clears the visible status,
     * keeping sessions unless `discard_progress` is true. Clearing an inherited status resumes
     * the show. Check the resulting state before clearing again.
     */
    public function status(
        #[CurrentUser] User $viewer,
        UpdateMediaStatusRequest $request,
        PrepareHistoryItem $prepare,
        TitleStore $persist,
        SetMediaStatus $setStatus,
        DropAttempt $drop,
        ResumeAttempt $resume,
        PositionWrites $written,
    ): PositionWritten {
        $status = $request->status();

        if (! $request->wantsDrop() && $status === null) {
            $sessions = $request->loggedSessions();
            $item = ($sessions === LoggedSessions::Discard
                ? $request->storedItem()
                : $prepare->execute($viewer, $request->mediaType(), $request->mediaRef())) ?? throw new NothingToTakeOff('No title for this type and ref.');
            $resume->execute($viewer, $item, $sessions, expectedCycle: $request->expectedCycle());

            return $written->of($viewer, $item);
        }

        $playId = $request->playId();
        if ($playId !== null) {
            $item = $request->storedItem() ?? throw new CompletionChanged('No title for this entry.');
        } else {
            $item = $request->hasIssues() ? $prepare->execute($viewer, $request->mediaType(), $request->mediaRef()) : null;
            $item ??= $persist->persist($request->mediaType(), $request->mediaRef(), App::getLocale());
        }

        if ($request->wantsDrop()) {
            $drop->execute($viewer, $item, $request->droppedAt($item), $request->amount(), $playId);
        } else {
            $setStatus->execute($viewer, $item, $status, $playId);
        }

        return $written->of($viewer, $item);
    }

    /** Add a session or correct the total. Supply exactly one non-null amount in the title's unit. */
    public function progress(
        #[CurrentUser] User $viewer,
        UpdateProgressRequest $request,
        TitleStore $persist,
        LogProgress $log,
        PositionWrites $written,
    ): PositionWritten {
        $item = $persist->persist($request->mediaType(), $request->mediaRef(), App::getLocale());

        $log->execute($viewer, $item, $request->addAmount(), $request->setAmount());

        return $written->of($viewer, $item);
    }

    public function favorite(
        #[CurrentUser] User $viewer,
        UpdateFavoriteRequest $request,
        TitleStore $persist,
        SetFavorite $favorite,
        PositionWrites $written,
    ): PositionWritten {
        $item = $persist->persist($request->mediaType(), $request->mediaRef(), App::getLocale());

        $favorite->execute($viewer, $item, $request->boolean('favorite'));

        return $written->of($viewer, $item);
    }

    public function lists(
        #[CurrentUser] User $viewer,
        UpdateListsRequest $request,
        TitleStore $persist,
        SyncListMembership $sync,
        PositionWrites $written,
    ): PositionWritten {
        $item = $persist->persist($request->mediaType(), $request->mediaRef(), App::getLocale());

        // Ids that are not the caller's lists are ignored, not rejected —
        // the action intersects with what the user owns.
        $sync->execute($viewer, $item, $request->listIds());

        return $written->of($viewer, $item);
    }
}
