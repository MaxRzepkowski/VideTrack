<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Library\StartOver;
use App\Actions\Media\PrepareHistoryItem;
use App\Exceptions\CannotStartOver;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StartOverRequest;
use App\Http\Responses\PositionWrites;
use App\Http\Responses\PositionWritten;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;

/**
 * A new attempt beside the history: what is recorded stays, a drop included.
 * Anything else written to a title changes its current attempt.
 */
class AttemptController extends Controller
{
    public function store(
        #[CurrentUser] User $viewer,
        StartOverRequest $request,
        PrepareHistoryItem $prepare,
        StartOver $startOver,
        PositionWrites $written,
    ): PositionWritten {
        $item = $prepare->execute($viewer, $request->mediaType(), $request->mediaRef())
            ?? throw new CannotStartOver('No title for this type and ref.');

        $startOver->execute($viewer, $item, $request->status(), $request->watchedAt(), $request->amount());

        return $written->of($viewer, $item, status: 201);
    }
}
