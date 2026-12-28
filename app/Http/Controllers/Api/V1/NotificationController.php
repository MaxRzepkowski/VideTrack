<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\ReadAllNotifications;
use App\Actions\ReadNotification;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PageRequest;
use App\Http\Resources\Api\V1\ApiCollection;
use App\Http\Resources\Api\V1\NotificationResource;
use App\Models\User;
use App\Notifications\NotificationCopy;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class NotificationController extends Controller
{
    /**
     * The user's notification feed, newest first: each one worded in the
     * language of the request, the raw event data beside it for a client that
     * words its own.
     */
    public function index(#[CurrentUser] User $viewer, PageRequest $request, NotificationCopy $copy): JsonResponse
    {
        $locale = App::getLocale();
        $timezone = $viewer->preferences->effectiveTimezone();

        return (new ApiCollection(
            $viewer->notifications()->paginate($request->perPage())->withQueryString()
                ->through(fn (DatabaseNotification $notification): NotificationResource => new NotificationResource($copy->entry($notification, $locale, $timezone))),
            NotificationResource::class,
        ))->response($request);
    }

    public function read(#[CurrentUser] User $viewer, string $notification, ReadNotification $read): Response
    {
        // Scoped to the caller's own feed — a foreign id just 404s.
        $found = $viewer->notifications()->findOrFail($notification);

        $read->execute($found);

        return response()->noContent();
    }

    public function readAll(#[CurrentUser] User $viewer, ReadAllNotifications $readAll): Response
    {
        $readAll->execute($viewer);

        return response()->noContent();
    }
}
