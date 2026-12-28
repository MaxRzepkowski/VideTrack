<?php

namespace App\Actions\Media;

use App\Accounts\Preferences\NotificationEvent;
use App\Catalog\Creators\CreatorKind;
use App\Library\Data\CollectionSyncResult;
use App\Models\Follow;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\NotificationMemory;
use App\Notifications\Events\CollectionParts;
use App\Notifications\Events\CreatorNewTitle;
use App\Notifications\MediaEventPayload;
use App\Support\Numbers;
use App\Tracking\UpcomingTitleWindow;
use Generator;
use Illuminate\Support\LazyCollection;

/**
 * "A new part of a series you follow" — the one engine behind film sagas,
 * book series and game series, because all three are provider collections.
 *
 * The criterion is explicit and narrow: the bell on the collection page, in
 * follow mode. A guess from watched parts does not qualify — a saga browsed
 * once out of curiosity must stay silent — and the notifications row of
 * titles followed creators bring in can still silence it, as it does a
 * person's or a company's new title.
 *
 * The event fires when the provider ADDS the part, not on its release day:
 * the release itself is covered for anyone whose countdowns the part enters.
 * Only a part still to come is news, by the window a followed creator's
 * titles answer to: one filed under the saga long after it came out is the
 * provider tidying its catalog, and one without a date yet is news once
 * it gets one, as the new date of a part the saga's bell follows.
 */
final readonly class NotifyCollectionAdditions
{
    /**
     * Up to this many new parts, each gets its own notification; more (a
     * re-indexed saga) arrive as one, listing them all on its page.
     */
    private const SEPARATE_UP_TO = 5;

    private const REMOVAL_BATCH_SIZE = 200;

    public function __construct(
        private SendMediaNotification $send,
        private UpcomingTitleWindow $window,
    ) {}

    /**
     * @return int notifications actually sent
     */
    public function execute(CollectionSyncResult $result): int
    {
        // Materialization is not a change: every part of a freshly opened
        // collection counts as "added", and announcing twenty of them would
        // be the loudest possible bug.
        if ($result->wasCreated) {
            return 0;
        }

        $this->rememberRemovals($result);

        if ($result->addedItemIds === []) {
            return 0;
        }

        $followers = Follow::query()
            ->ringingFor(CreatorKind::Collection, $result->list->id)
            ->with('user')
            ->get()
            // Who switched the news off is not asked about each part; what is left of it, `wantedBy` decides per part.
            ->filter(fn (Follow $follow): bool => $follow->user->preferences->notifies(NotificationEvent::CollectionItems));

        if ($followers->isEmpty()) {
            return 0;
        }

        $items = MediaItem::query()->whereIn('id', $result->addedItemIds)->get()
            ->filter(fn (MediaItem $item): bool => $this->window->admitsStored($item))
            ->sortBy(fn (MediaItem $item): int|false => array_search($item->id, $result->addedItemIds, true))
            ->values();

        if ($items->isEmpty()) {
            return 0;
        }

        $keys = [];
        foreach ($items as $item) {
            $keys[] = CreatorNewTitle::key($item);
            $keys[] = CollectionParts::topic($result->list->id, $item->id);
        }

        $userIds = $followers->map(fn (Follow $follow): int => $follow->user_id)->all();
        $memory = [];
        foreach (NotificationMemory::query()->whereIn('user_id', $userIds)->whereIn('key', $keys)->cursor() as $row) {
            $memory[$row->user_id][$row->key] = $row->value;
        }

        $sent = 0;
        foreach ($followers as $follow) {
            $known = $memory[$follow->user_id] ?? [];
            foreach ($this->payloads($result->list, $items, $known) as $payload) {
                if ($payload->wantedBy($follow->user)) {
                    $sent += (int) $this->send->execute($follow->user, $payload);
                }
            }
        }

        return $sent;
    }

    /**
     * Group only the titles still new to this account. A title already
     * announced on its own, in a batch or by a creator can still return.
     *
     * @param  iterable<MediaItem>  $items
     * @param  array<string, string|null>  $known
     * @return list<MediaEventPayload>
     */
    private function payloads(MediaList $list, iterable $items, array $known): array
    {
        $parts = [];
        $returning = [];
        foreach ($items as $item) {
            $topic = CollectionParts::topic($list->id, $item->id);

            if (array_key_exists($topic, $known) && $known[$topic] === null) {
                $returning[$item->id] = $topic;
            } elseif (array_key_exists(CreatorNewTitle::key($item), $known)) {
                continue;
            }

            $parts[] = $item;
        }

        return count($parts) <= self::SEPARATE_UP_TO
            ? array_map(fn (MediaItem $item): MediaEventPayload => CollectionParts::of($list, [$item], $returning), $parts)
            : [CollectionParts::of($list, $parts, $returning)];
    }

    /**
     * A part leaving opens its own topic for the next arrival. Keep the
     * title's original announcement intact for creators and other collections.
     *
     * Even a muted bell can be switched on again before the part returns.
     */
    private function rememberRemovals(CollectionSyncResult $result): void
    {
        if ($result->removedItemIds === []) {
            return;
        }

        $userIds = Numbers::ints(Follow::query()->where('list_id', $result->list->id)->pluck('user_id'));
        if ($userIds === []) {
            return;
        }

        $rows = LazyCollection::make(static function () use ($result, $userIds): Generator {
            $now = now();
            foreach ($result->removedItemIds as $itemId) {
                $topic = CollectionParts::topic($result->list->id, $itemId);
                foreach ($userIds as $userId) {
                    yield ['user_id' => $userId, 'key' => $topic, 'value' => null, 'said_at' => $now];
                }
            }
        });

        foreach ($rows->chunk(self::REMOVAL_BATCH_SIZE) as $chunk) {
            NotificationMemory::query()->upsert($chunk->all(), ['user_id', 'key'], ['value', 'said_at']);
        }
    }
}
