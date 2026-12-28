<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Library\MovePartHistory;
use App\Exceptions\CannotMoveHistory;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\MovePartHistoryRequest;
use App\Http\Responses\PositionWrites;
use App\Http\Responses\PositionWritten;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;

class MovePartHistoryController extends Controller
{
    /** Move an archived episode's plays and marks to a current episode of the same show. */
    public function __invoke(
        #[CurrentUser] User $viewer,
        MovePartHistoryRequest $request,
        MovePartHistory $move,
        PositionWrites $written,
    ): PositionWritten {
        $source = $request->storedItem() ?? throw new CannotMoveHistory;
        $moved = $move->execute($viewer, $source, $request->integer('target_id'), $request->string('target_ref')->toString());

        return $written->of($viewer, $moved['to'], previous: $moved['from']);
    }
}
