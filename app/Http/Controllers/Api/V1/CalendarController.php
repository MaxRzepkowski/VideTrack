<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CalendarRequest;
use App\Http\Resources\Api\V1\ApiCollection;
use App\Http\Resources\Api\V1\CalendarDayResource;
use App\Library\LibraryStates;
use App\Models\User;
use App\Tracking\Data\CalendarDay;
use App\Tracking\Surfaces\CalendarDays;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

/**
 * Releases in a window, from the same sources and preferences the calendar
 * page uses (the tracking matrix plus per-title bell exceptions), each with
 * the user's state.
 */
class CalendarController extends Controller
{
    public function __invoke(#[CurrentUser] User $viewer, CalendarRequest $request, CalendarDays $calendar, LibraryStates $states): JsonResponse
    {
        $from = $request->from()->toDateString();
        $to = $request->to()->toDateString();

        $days = $calendar->range($viewer, $from, $to);
        $resolved = $states->resolve($viewer, collect($days)->flatMap(fn (CalendarDay $day): array => $day->cards()));

        // Spelled out rather than CalendarDayResource::collection(): the API
        // reference reads the day's shape and the window's meta from here.
        return (new ApiCollection(array_map(fn (CalendarDay $day) => new CalendarDayResource($day, $resolved), $days), CalendarDayResource::class))
            ->additional(['meta' => ['from' => $from, 'to' => $to]])
            ->response($request);
    }
}
