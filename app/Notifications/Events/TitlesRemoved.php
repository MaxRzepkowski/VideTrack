<?php

namespace App\Notifications\Events;

use App\Catalog\MediaItemSummaries;
use App\Models\MediaItem;
use App\Notifications\Copy\CopyFormat;
use App\Notifications\Data\EventLine;
use App\Notifications\MediaEventPayload;
use App\Notifications\MediaEventType;
use App\Support\Payload;
use InvalidArgumentException;

/** Titles of the user's library their source no longer has. */
final readonly class TitlesRemoved implements EventKind
{
    public function __construct(private CopyFormat $format) {}

    /**
     * Every title of the user's library that became an archive entry in one
     * refresh, as one event.
     *
     * @param  list<MediaItem>  $items
     */
    public static function of(array $items): MediaEventPayload
    {
        if ($items === []) {
            throw new InvalidArgumentException('A removal event names at least one title.');
        }

        $summaries = array_map(fn (MediaItem $item): array => MediaItemSummaries::summary($item)->jsonSerialize(), $items);

        return new MediaEventPayload(
            type: MediaEventType::TitlesRemoved,
            key: 'titles_removed:'.md5(implode(',', array_map(fn (MediaItem $item): int => $item->id, $items))),
            media: $summaries[0],
            items: $summaries,
            // Back at the provider and gone again later is news again.
            forgottenWithInbox: true,
        );
    }

    /**
     * The same episodes can return and later disappear again. Their
     * withdrawal dates distinguish those changes even with the first
     * notification still in the viewer's inbox.
     *
     * @param  non-empty-list<MediaItem>  $episodes
     */
    public static function episodes(array $episodes, MediaItemSummaries $cards): MediaEventPayload
    {
        $summaries = array_map(fn (MediaItem $episode): array => $cards->inContext($episode)->jsonSerialize(), $episodes);
        $withdrawals = array_map(fn (MediaItem $episode): string => $episode->id.':'.$episode->gone_at?->getTimestamp(), $episodes);

        return new MediaEventPayload(
            type: MediaEventType::TitlesRemoved,
            key: 'episodes_removed:'.md5(implode(',', $withdrawals)),
            media: $summaries[0],
            showTitle: Payload::string(Payload::map($summaries[0]['extra']), 'showTitle'),
            items: $summaries,
            forgottenWithInbox: true,
        );
    }

    public function title(MediaEventPayload $event, string $locale): string
    {
        if ($event->showTitle !== null) {
            return trans_choice('notifications.watched_episodes_removed', count($event->titles()), ['title' => $event->showTitle], $locale);
        }

        return trans_choice('notifications.count_title_from_your_library_is', count($event->titles()), [], $locale);
    }

    public function detail(MediaEventPayload $event, string $locale): array
    {
        if ($event->showTitle !== null) {
            return $event->listsSeveral()
                ? $this->format->preview(array_map(fn (array $item): string => $this->format->episodeCode($item), $event->items ?? []), $locale)
                : [$this->format->episodeCode($event->media), $event->title()];
        }

        return $this->format->titlesPreview($event, $locale);
    }

    public function line(MediaEventPayload $event, string $locale): EventLine
    {
        if ($event->showTitle !== null) {
            return new EventLine(
                subject: $event->showTitle,
                label: trans_choice('notifications.episodes_removed', count($event->titles()), [], $locale),
                facts: $this->detail($event, $locale),
            );
        }

        return new EventLine(subject: $this->title($event, $locale), label: '', facts: $this->detail($event, $locale));
    }
}
