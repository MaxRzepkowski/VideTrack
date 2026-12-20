<?php

namespace App\Notifications\Events;

use App\Catalog\MediaItemSummaries;
use App\Catalog\TitleStatus;
use App\Models\MediaItem;
use App\Notifications\Data\EventLine;
use App\Notifications\MediaEventPayload;
use App\Notifications\MediaEventType;

/** A show's next season announced. */
final readonly class SeasonAnnounced implements EventKind
{
    /**
     * `$cameBackAs`: the status a show that had stopped returns with. Its
     * season says the news, and settles the status, so the show ending again
     * later is a change.
     */
    public static function of(MediaItem $root, int $season, ?TitleStatus $cameBackAs = null): MediaEventPayload
    {
        return new MediaEventPayload(
            type: MediaEventType::SeasonAnnounced,
            key: "season_announced:{$root->type}:{$root->provider_ref}:{$season}",
            media: MediaItemSummaries::summary($root)->jsonSerialize(),
            season: $season,
            settles: $cameBackAs === null ? [] : [ShowStatus::topicOf($root) => ShowStatus::keyOf($root, $cameBackAs->value)],
        );
    }

    public function title(MediaEventPayload $event, string $locale): string
    {
        return __('notifications.new_season_of_title_announced', ['title' => $event->title()], $locale);
    }

    public function detail(MediaEventPayload $event, string $locale): array
    {
        return [__('common.season_number', ['number' => (string) $event->season], $locale)];
    }

    public function line(MediaEventPayload $event, string $locale): EventLine
    {
        return new EventLine(subject: $event->title(), label: __('notifications.season_number_announced', ['number' => (string) $event->season], $locale));
    }
}
