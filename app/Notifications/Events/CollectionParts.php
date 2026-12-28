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

/** Parts a followed collection gained. */
final readonly class CollectionParts implements EventKind
{
    public function __construct(private CopyFormat $format) {}

    public static function topic(int $collectionId, int $itemId): string
    {
        return "collection_part:{$collectionId}:{$itemId}";
    }

    /**
     * One part is a new title, keyed as a creator's is, so a re-run of the
     * weekly sync never repeats it and a director's bell that said it first
     * is not echoed. Several at once (a re-indexed saga) are one event that
     * lists them, keyed by the set.
     *
     * @param  list<MediaItem>  $parts
     * @param  array<int, string>  $returning  topics opened by a removal, keyed by part id
     */
    public static function of(MediaList $collection, array $parts, array $returning = []): MediaEventPayload
    {
        $first = $parts[0] ?? throw new InvalidArgumentException('A collection event names at least one part.');
        $source = $collection->collectionSource() ?? throw new InvalidArgumentException('Only a provider collection gains parts.');
        $summaries = array_map(fn (MediaItem $item): array => MediaItemSummaries::summary($item)->jsonSerialize(), $parts);
        $several = count($parts) > 1;
        $ids = array_map(fn (MediaItem $item): int => $item->id, $parts);
        sort($ids);

        $key = $several
            ? "collection_items:{$collection->id}:".md5(implode(',', $ids))
            : CreatorNewTitle::key($first);

        // A return can repeat the exact same event key. Claim it on one
        // reopened topic and settle the rest in the same transaction.
        $topics = array_intersect_key($returning, array_flip($ids));
        ksort($topics);
        $topic = array_shift($topics);
        $titles = $several || $topic !== null ? array_map(CreatorNewTitle::key(...), $parts) : [];

        return new MediaEventPayload(
            type: MediaEventType::CollectionNewItem,
            key: $key,
            topic: $topic,
            settles: array_combine($titles, $titles) + array_fill_keys($topics, $key),
            media: $summaries[0],
            date: $several ? null : $first->release_date?->toDateString(),
            items: $several ? $summaries : null,
            collectionTitle: ListTitles::shown($collection),
            collectionProvider: $source['provider'],
            collectionRef: $source['ref'],
        );
    }

    /**
     * The series has to be named: the part's own title says nothing about which collection just grew.
     * A stored event that lost the name still says it is a part of one.
     */
    public function title(MediaEventPayload $event, string $locale): string
    {
        $count = count($event->titles());

        if ($event->collectionTitle === null) {
            return $event->listsSeveral()
                ? trans_choice('notifications.count_new_parts_of_a_collection', $count, [], $locale)
                : __('notifications.new_part_of_a_collection', [], $locale);
        }

        $collection = ['collection' => $event->collectionTitle];

        return $event->listsSeveral()
            ? trans_choice('notifications.count_new_parts_of_collection', $count, $collection, $locale)
            : __('notifications.new_part_of_collection', $collection, $locale);
    }

    public function detail(MediaEventPayload $event, string $locale): array
    {
        return $this->format->newTitles($event, $locale);
    }

    public function line(MediaEventPayload $event, string $locale): EventLine
    {
        if ($event->listsSeveral()) {
            return new EventLine(subject: $this->title($event, $locale), label: '', facts: $this->detail($event, $locale));
        }

        return new EventLine(subject: $event->title(), label: $this->title($event, $locale), facts: $this->format->dateFact($event, $locale));
    }
}
