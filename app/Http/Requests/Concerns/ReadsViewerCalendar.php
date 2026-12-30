<?php

namespace App\Http\Requests\Concerns;

use App\Accounts\UserCalendar;
use App\Models\User;
use LogicException;

/**
 * For a request only a signed-in user reaches, whose days and wall times are
 * the user's own: "today" and "21:30" as their clock shows them, not the
 * instance's.
 */
trait ReadsViewerCalendar
{
    protected function viewerCalendar(): UserCalendar
    {
        $viewer = $this->user();

        return UserCalendar::of($viewer instanceof User ? $viewer : throw new LogicException('Only a signed-in user reaches '.static::class.'.'));
    }
}
