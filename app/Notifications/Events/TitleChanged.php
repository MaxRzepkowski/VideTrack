<?php

namespace App\Notifications\Events;

use App\Catalog\MediaItemSummaries;
use App\Models\MediaItem;
use App\Notifications\Data\EventLine;
use App\Notifications\Data\ValueChange;
use App\Notifications\MediaEventPayload;
use App\Notifications\MediaEventType;

/** A title not yet out took a new name: "Untitled Marvel Project" became the film people will look for. */
final readonly class TitleChanged implements EventKind
{
    /**
     * The title, as `$root` now names it, renamed from `$oldTitle`. Keyed by
     * the new name, so a title going back and forth between two names tells
     * of each once.
     */
    public static function of(MediaItem $root, string $oldTitle): MediaEventPayload
    {
        $card = MediaItemSummaries::summary($root);
        $name = substr(hash('sha256', $card->title), 0, 16);

        return new MediaEventPayload(
            type: MediaEventType::TitleChanged,
            key: "title_changed:{$card->type}:{$card->ref}:{$name}",
            media: $card->jsonSerialize(),
            oldTitle: $oldTitle,
        );
    }

    /** Both names; a stored event that lost the old one names the new. */
    public function title(MediaEventPayload $event, string $locale): string
    {
        if ($event->oldTitle === null) {
            return __('notifications.title_was_renamed', ['title' => $event->title()], $locale);
        }

        return __('notifications.old_title_is_now_called_title', ['old' => $event->oldTitle, 'title' => $event->title()], $locale);
    }

    /** The headline says it all: both names are in it. */
    public function detail(MediaEventPayload $event, string $locale): array
    {
        return [];
    }

    public function line(MediaEventPayload $event, string $locale): EventLine
    {
        return new EventLine(
            subject: $event->title(),
            label: __('notifications.title_change', [], $locale),
            change: $event->oldTitle === null ? null : new ValueChange(from: $event->oldTitle, to: $event->title()),
        );
    }
}
