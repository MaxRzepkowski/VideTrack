<?php

namespace App\Actions\Tracking;

use App\Models\CatalogEvent;
use App\Models\HiddenEvent;
use App\Models\User;

/** Takes an event off the user's calendar, iCal feed and "live" button; answers whether it was on them. */
final readonly class HideEvent
{
    public function execute(User $user, CatalogEvent $event): bool
    {
        return HiddenEvent::query()->firstOrCreate(['user_id' => $user->id, 'catalog_event_id' => $event->id])->wasRecentlyCreated;
    }
}
