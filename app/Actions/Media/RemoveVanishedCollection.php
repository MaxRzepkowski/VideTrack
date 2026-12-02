<?php

namespace App\Actions\Media;

use App\Catalog\Creators\CreatorKind;
use App\Models\Follow;
use App\Models\ListItem;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Notifications\Events\CollectionRemoved;

/**
 * A collection its provider no longer has: removed, and whoever followed it
 * told so, with the parts it held. The news is read before the removal takes
 * the bells and the list with it, and sent once the removal went through.
 * A collection with no parts left says nothing.
 */
final readonly class RemoveVanishedCollection
{
    public function __construct(
        private DeleteCollection $delete,
        private SendMediaNotification $send,
    ) {}

    public function execute(MediaList $collection): void
    {
        $followers = Follow::query()->ringingFor(CreatorKind::Collection, $collection->id)->with('user')->get();
        $parts = array_values($collection->items()->with('mediaItem')->get()
            ->map(fn (ListItem $item): ?MediaItem => $item->mediaItem)
            ->filter()
            ->all());
        $event = $followers->isEmpty() || $parts === [] ? null : CollectionRemoved::of($collection, $parts);

        $this->delete->execute($collection);

        if ($event === null) {
            return;
        }

        foreach ($followers as $follow) {
            if ($event->wantedBy($follow->user)) {
                $this->send->execute($follow->user, $event);
            }
        }
    }
}
