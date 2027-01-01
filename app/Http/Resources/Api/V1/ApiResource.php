<?php

namespace App\Http\Resources\Api\V1;

use App\Accounts\UserCalendar;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

/**
 * Every resource of API v1: its lists page in the API's own spelling.
 */
abstract class ApiResource extends JsonResource
{
    /**
     * @param  mixed  $resource
     */
    protected static function newCollection($resource): AnonymousResourceCollection
    {
        return new ApiCollection($resource, static::class);
    }

    /** The calendar a day without an hour is worded on: the signed-in user's. */
    protected function viewerCalendar(Request $request): UserCalendar
    {
        $viewer = $request->user();

        return UserCalendar::of($viewer instanceof User ? $viewer : throw new LogicException('Only a signed-in user reads '.static::class.'.'));
    }
}
