<?php

namespace App\Notifications\Events;

use App\Catalog\MediaItemSummaries;
use App\Library\ListTitles;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Notifications\Copy\CopyFormat;
use App\Notifications\Data\EventLine;
use App\Notifications\MediaEventPayload;
use App\Notifications\MediaEventType;
use InvalidArgumentException;

/** A followed collection its source no longer has; its parts stay. */
final readonly class CollectionRemoved implements EventKind
{
    public function __construct(private CopyFormat $format) {}

    /**
     * Keyed by the collection at its provider: it goes once, so a second
     * removal of the same saga is the same news.
     *
     * @param  list<MediaItem>  $parts
     */
    public static function of(MediaList $collection, array $parts): MediaEventPayload
    {
        if ($parts === []) {
            throw new InvalidArgumentException('A removed collection names at least one part.');
        }

        $source = $collection->collectionSource() ?? throw new InvalidArgumentException('Only a provider collection is removed at its source.');
        $summaries = array_map(fn (MediaItem $item): array => MediaItemSummaries::summary($item)->jsonSerialize(), $parts);

        return new MediaEventPayload(
            type: MediaEventType::CollectionRemoved,
            key: "collection_removed:{$source['provider']}:{$source['ref']}",
            media: $summaries[0],
            items: $summaries,
            collectionTitle: ListTitles::shown($collection),
            collectionProvider: $source['provider'],
            collectionRef: $source['ref'],
            // Back at the provider and gone again later is news again.
            forgottenWithInbox: true,
        );
    }

    /** Named after the collection; a stored event that lost the name still says one is gone. */
    public function title(MediaEventPayload $event, string $locale): string
    {
        return $event->collectionTitle === null
            ? __('notifications.a_collection_is_no_longer_at_its_source', [], $locale)
            : __('notifications.collection_is_no_longer_at_its_source', ['collection' => $event->collectionTitle], $locale);
    }

    public function detail(MediaEventPayload $event, string $locale): array
    {
        return $this->format->titlesPreview($event, $locale);
    }

    public function line(MediaEventPayload $event, string $locale): EventLine
    {
        return new EventLine(subject: $this->title($event, $locale), label: '', facts: $this->detail($event, $locale));
    }
}
