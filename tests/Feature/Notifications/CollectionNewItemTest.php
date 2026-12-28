<?php

use App\Actions\Media\NotifyCollectionAdditions;
use App\Actions\Media\RefreshCollection;
use App\Actions\Media\SendMediaNotification;
use App\Catalog\Data\CollectionDetails;
use App\Catalog\MediaItemSummaries;
use App\Enums\FollowMode;
use App\Library\Data\CollectionSyncResult;
use App\Models\Follow;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\NotificationMemory;
use App\Models\User;
use App\Notifications\Events\CreatorNewTitle;
use App\Notifications\MediaEventType;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** The three original parts plus Resurrections. */
function matrixGrown(): array
{
    return [
        ['id' => 603, 'title' => 'The Matrix', 'poster_path' => '/m1.jpg', 'release_date' => '1999-03-30'],
        ['id' => 604, 'title' => 'The Matrix Reloaded', 'poster_path' => '/m2.jpg', 'release_date' => '2003-05-15'],
        ['id' => 624860, 'title' => 'The Matrix Resurrections', 'poster_path' => '/m4.jpg', 'release_date' => '2027-12-22'],
    ];
}

test('a new part notifies whoever follows the collection', function () {
    Http::fake(matrixSequence(matrixGrown()));

    $user = User::factory()->create();
    $list = openMatrix($user);

    followCollection($user, $list, FollowMode::Follow);

    runRefresh();

    $notification = $user->notifications()->sole();

    expect($notification->data['event'])->toBe('collection_new_item')
        ->and($notification->data['media']['title'])->toBe('The Matrix Resurrections')
        ->and($notification->data['collectionTitle'])->toBe('The Matrix Collection')
        ->and($notification->data['collectionProvider'])->toBe('tmdb')
        ->and($notification->data['collectionRef'])->toBe('2344')
        ->and($notification->data['key'])->toBe('new_title:movie:624860');
});

test("a new part answers to the notifications row of the creators' titles, as its kind of title has it", function (array $preferences, bool $announced) {
    Http::fake(matrixSequence(matrixGrown()));

    $user = User::factory()->create(['preferences' => $preferences]);
    $list = openMatrix($user);

    followCollection($user, $list, FollowMode::Follow);

    runRefresh();

    expect($user->notifications()->count())->toBe($announced ? 1 : 0);
})->with([
    'the defaults' => [[], true],
    'the default row off' => [['notifications_creators' => false], false],
    "the films' own row off" => [['type_sources' => ['movie' => ['notifications' => ['backlog']]]], false],
    "the films' own row on, the default off" => [['notifications_creators' => false, 'type_sources' => ['movie' => ['notifications' => ['creator']]]], true],
    'the event switched off' => [['notify_collection_items' => false], false],
]);

test('a part the provider files under the saga long after it came out is not news', function () {
    Http::fake([
        ...matrixSequence([
            ...matrixGrown(),
            ['id' => 55931, 'title' => 'The Animatrix', 'poster_path' => '/a.jpg', 'release_date' => '2003-06-03'],
            ['id' => 999001, 'title' => 'The Matrix: Untitled', 'poster_path' => null, 'release_date' => ''],
        ]),
        '*/movie/55931*' => Http::response(['id' => 55931, 'title' => 'The Animatrix', 'poster_path' => '/a.jpg', 'release_date' => '2003-06-03']),
        '*/movie/999001*' => Http::response(['id' => 999001, 'title' => 'The Matrix: Untitled', 'poster_path' => null, 'release_date' => '']),
    ]);

    $user = User::factory()->create();
    $list = openMatrix($user);
    followCollection($user, $list, FollowMode::Follow);

    runRefresh();

    // The same window as a followed director's: only what is still ahead.
    expect($user->notifications()->get()->pluck('data.media.title')->all())->toBe(['The Matrix Resurrections'])
        ->and($list->items()->count())->toBe(5);
});

test("a game series' next game is news once it has a date, an undated one not yet", function () {
    enableGamesModule();
    $user = User::factory()->create();
    $series = MediaList::factory()->collection('igdb', '62')->create(['title' => 'The Witcher']);
    Follow::factory()->create(['user_id' => $user->id, 'list_id' => $series->id]);

    $dated = MediaItem::factory()->game()->create(['title' => 'The Witcher 4', 'release_date' => today()->addYear()->toDateString()]);
    $undated = MediaItem::factory()->game()->create(['title' => 'The Witcher Remake', 'release_date' => null]);

    app(NotifyCollectionAdditions::class)->execute(new CollectionSyncResult($series, [$dated->id, $undated->id], [], wasCreated: false));

    expect($user->notifications()->get()->pluck('data.media.title')->all())->toBe(['The Witcher 4']);
});

test("a book series' new volume notifies its followers, a new companion nobody", function () {
    enableBooksModule();
    $grown = jsonFixture('hardcover/series');
    // The Two Towers stands in for a volume still to come.
    $grown['data']['series_by_pk']['book_series'][4]['book']['release_date'] = today()->addMonths(3)->toDateString();
    $grown['data']['series_by_pk']['book_series'][] = ['position' => 3.5, 'book' => ['id' => 9001, 'title' => 'A companion novella']];
    $first = $grown;
    // Before: The Two Towers not out yet, the novella not written.
    $first['data']['series_by_pk']['book_series'] = array_slice($grown['data']['series_by_pk']['book_series'], 0, 4);

    fakeHardcoverSeries($first, $grown);

    $user = User::factory()->create();
    $this->actingAs($user)->get(route('collections.show', ['provider' => 'hardcover', 'ref' => '127396']));
    $list = MediaList::query()->collections()->sole();

    followCollection($user, $list, FollowMode::Follow);

    runRefresh();

    $notification = $user->notifications()->sole();

    expect($notification->data['event'])->toBe('collection_new_item')
        ->and($notification->data['media']['title'])->toBe('The Two Towers')
        ->and($notification->data['collectionTitle'])->toBe('Middle Earth')
        ->and($notification->data['collectionProvider'])->toBe('hardcover');
});

test('a collection without a bell notifies nobody', function () {
    Http::fake(matrixSequence(matrixGrown()));

    $user = User::factory()->create();
    openMatrix($user);

    runRefresh();

    expect($user->notifications()->count())->toBe(0);
});

test('a muted collection stays silent', function () {
    Http::fake(matrixSequence(matrixGrown()));

    $user = User::factory()->create();
    $list = openMatrix($user);

    followCollection($user, $list, FollowMode::Mute);

    runRefresh();

    expect($user->notifications()->count())->toBe(0);
});

test('the toggle switches the event off, not the bell on the new part', function () {
    Http::fake(matrixSequence(matrixGrown()));

    $user = User::factory()->create(['preferences' => ['notify_collection_items' => false]]);
    $list = openMatrix($user);

    followCollection($user, $list, FollowMode::Follow);

    runRefresh();

    $part = MediaItem::query()->where('type', 'movie')->where('provider_ref', '624860')->sole();

    expect($user->notifications()->count())->toBe(0)
        ->and($user->follows()->where('media_item_id', $part->id)->value('mode'))->toBe(FollowMode::Follow);
});

test('materializing a collection never announces its existing parts', function () {
    Http::fake(matrixSequence(matrixGrown()));

    $user = User::factory()->create();

    // The bell can only be clicked once the page exists, but the very first
    // sync must be silent no matter who is watching.
    $list = openMatrix($user);

    expect($user->notifications()->count())->toBe(0)
        ->and($list->items()->count())->toBe(2);
});

test('running the task twice does not repeat the event', function () {
    Http::fake(matrixSequence(matrixGrown()));

    $user = User::factory()->create();
    $list = openMatrix($user);

    followCollection($user, $list, FollowMode::Follow);

    runRefresh();
    runRefresh();

    expect($user->notifications()->count())->toBe(1);
});

test('a part dropped by the provider notifies nobody', function () {
    // The second fetch LOSES Reloaded instead of gaining anything.
    Http::fake(matrixSequence([
        ['id' => 603, 'title' => 'The Matrix', 'poster_path' => '/m1.jpg', 'release_date' => '1999-03-30'],
    ]));

    $user = User::factory()->create();
    $list = openMatrix($user);

    followCollection($user, $list, FollowMode::Follow);

    runRefresh();

    expect($user->notifications()->count())->toBe(0)
        ->and($list->items()->count())->toBe(1);
});

test('only the followers of that collection hear about it', function () {
    Http::fake(matrixSequence(matrixGrown()));

    $follower = User::factory()->create();
    $bystander = User::factory()->create();
    $list = openMatrix($follower);

    followCollection($follower, $list, FollowMode::Follow);

    runRefresh();

    expect($follower->notifications()->count())->toBe(1)
        ->and($bystander->notifications()->count())->toBe(0);
});

test('the new part inherits the saga bell', function () {
    Http::fake(matrixSequence(matrixGrown()));

    $user = User::factory()->create();
    $list = openMatrix($user);

    followCollection($user, $list, FollowMode::Follow);

    runRefresh();

    $item = MediaItem::query()->where('provider_ref', '624860')->sole();
    $row = $user->follows()->where('media_item_id', $item->id)->sole();

    expect($row->mode)->toBe(FollowMode::Follow)
        ->and($row->viaLists()->pluck('lists.id')->all())->toBe([$list->id])
        // Nothing is written to the backlog — the bell alone carries it.
        ->and($user->watchlist()->items()->where('media_item_id', $item->id)->exists())->toBeFalse();
});

test('a manual refresh delivers the event instead of swallowing it', function () {
    Http::fake(matrixSequence(matrixGrown()));

    $user = User::factory()->create();
    $list = openMatrix($user);

    followCollection($user, $list, FollowMode::Follow);

    Cache::flush();

    $this->actingAs($user)
        ->post(route('collections.refresh', ['provider' => 'tmdb', 'ref' => '2344']))
        ->assertRedirect();

    expect($user->notifications()->count())->toBe(1);
});

test('more than five new parts arrive as one notification listing them all', function () {
    $more = array_map(fn (int $id): array => ['id' => $id, 'title' => "Part {$id}", 'poster_path' => "/p{$id}.jpg", 'release_date' => '2027-01-01'], range(701, 706));

    Http::fake([
        ...matrixSequence([...matrixGrown(), ...$more]),
        ...array_combine(
            array_map(fn (int $id): string => "*/movie/{$id}*", range(701, 706)),
            array_map(fn (array $part) => Http::response($part), $more),
        ),
    ]);

    $user = User::factory()->create();
    $list = openMatrix($user);
    followCollection($user, $list, FollowMode::Follow);

    runRefresh();

    $notification = $user->notifications()->sole();

    expect($notification->data['event'])->toBe('collection_new_item')
        ->and($notification->data['items'])->toHaveCount(7)
        ->and(array_column($notification->data['items'], 'title'))->toContain('The Matrix Resurrections', 'Part 701');

    // Its page lists every part, and the parts carry the saga's bell.
    $this->actingAs($user)
        ->get(route('notifications.show', $notification->id))
        ->assertInertia(fn ($page) => $page->component('NotificationDetails')->has('items', 7));

    expect($user->follows()->whereNotNull('media_item_id')->count())->toBe(7);

    // A second run with the same parts stays silent.
    runRefresh();

    expect($user->notifications()->count())->toBe(1);
});

test('every real return to a collection rings once, whether the parts are grouped or separate', function () {
    $user = User::factory()->create();
    $list = MediaList::factory()->collection('tmdb', '2344')->create();
    Follow::factory()->create(['user_id' => $user->id, 'list_id' => $list->id]);
    $films = MediaItem::factory()->movie()->count(6)->create(['release_date' => today()->addMonth()]);
    $parts = $films->map(fn (MediaItem $film) => MediaItemSummaries::summary($film))->all();
    $refresh = fn (array $parts): int => app(RefreshCollection::class)->execute(
        'tmdb', new CollectionDetails('2344', 'Saga', parts: $parts), 'en',
    );

    expect($refresh($parts))->toBe(1);
    $original = $user->notifications()->sole();
    expect($original->data['items'])->toHaveCount(6);

    foreach ([1, 2] as $cycle) {
        expect($refresh(array_slice($parts, 1)))->toBe(0)
            ->and($list->items()->count())->toBe(5)
            ->and($refresh($parts))->toBe(1)
            ->and($refresh($parts))->toBe(0)
            ->and($user->notifications()->count())->toBe(1 + $cycle);
    }

    foreach ([1, 2] as $cycle) {
        expect($refresh([]))->toBe(0)
            ->and($list->items()->count())->toBe(0)
            ->and($refresh($parts))->toBe(1)
            ->and($refresh(array_reverse($parts)))->toBe(0)
            ->and($user->notifications()->count())->toBe(3 + $cycle);
    }

    $history = $user->notifications()->get();
    expect($original->fresh()->data)->toBe($original->data)
        ->and($history->pluck('data.items')->filter()->map(fn (array $items): int => count($items))->values()->all())->toBe([6, 6, 6])
        ->and($history->whereNull('data.items')->pluck('data.media.title')->all())->toBe([$parts[0]->title, $parts[0]->title]);
});

test('a replay in another grouping omits known titles for each account even after clearing the inbox', function () {
    $first = User::factory()->create();
    $second = User::factory()->create();
    $list = MediaList::factory()->collection('tmdb', '2344')->create();
    Follow::factory()->create(['user_id' => $first->id, 'list_id' => $list->id]);
    $films = MediaItem::factory()->movie()->count(13)->create(['release_date' => today()->addMonth()]);
    $ids = $films->modelKeys();
    $notify = fn (array $added, array $removed = []): int => app(NotifyCollectionAdditions::class)
        ->execute(new CollectionSyncResult($list, $added, $removed, wasCreated: false));

    expect($notify([$ids[0]]))->toBe(1);
    $first->notifications()->delete();
    Follow::factory()->create(['user_id' => $second->id, 'list_id' => $list->id]);

    expect($notify(array_slice($ids, 0, 7)))->toBe(2)
        ->and(array_column($first->notifications()->sole()->data['items'], 'title'))->toBe($films->slice(1, 6)->pluck('title')->all())
        ->and($second->notifications()->sole()->data['items'])->toHaveCount(7)
        ->and($notify([$ids[1]]))->toBe(0)
        ->and($notify([], [$ids[1]]))->toBe(0)
        ->and($notify(array_slice($ids, 0, 8)))->toBe(4)
        ->and($notify([], [$ids[2]]))->toBe(0)
        ->and($notify($ids))->toBe(2)
        ->and($notify($ids))->toBe(0);

    foreach ([$first, $second] as $user) {
        $history = $user->notifications()->get();
        $mixed = $history->sole('data.media.ref', $films[2]->provider_ref);
        expect($history->whereNull('data.items')->pluck('data.media.title')->all())
            ->toEqualCanonicalizing([$films[1]->title, $films[7]->title])
            ->and(array_column($mixed->data['items'], 'ref'))->toBe([$films[2]->provider_ref, ...$films->slice(8)->pluck('provider_ref')->all()]);
    }
});

test('a return is scoped to the collection and preserves creator news and other accounts', function () {
    $follower = User::factory()->create();
    $other = User::factory()->create();
    $list = MediaList::factory()->collection('tmdb', '2344')->create();
    $another = MediaList::factory()->collection('tmdb', '2345')->create();
    $film = MediaItem::factory()->movie()->create(['release_date' => today()->addMonth()]);
    $event = CreatorNewTitle::of(MediaEventType::CompanyNewTitle, $film, 'Studio');
    $send = app(SendMediaNotification::class);
    foreach ([$follower, $other] as $user) {
        $send->execute($user, $event);
        Follow::factory()->create(['user_id' => $user->id, 'list_id' => $another->id]);
    }
    Follow::factory()->create(['user_id' => $follower->id, 'list_id' => $list->id]);
    $before = NotificationMemory::query()->where('user_id', $other->id)->get()->toArray();
    $notify = app(NotifyCollectionAdditions::class);
    $addition = new CollectionSyncResult($list, [$film->id], [], wasCreated: false);

    expect($notify->execute($addition))->toBe(0)
        ->and($notify->execute(new CollectionSyncResult($list, [], [$film->id], wasCreated: false)))->toBe(0)
        ->and($notify->execute(new CollectionSyncResult($another, [$film->id], [], wasCreated: false)))->toBe(0)
        ->and($notify->execute($addition))->toBe(1)
        ->and($notify->execute($addition))->toBe(0)
        ->and($send->execute($follower, $event))->toBeFalse()
        ->and($follower->notifications()->count())->toBe(2)
        ->and($other->notifications()->count())->toBe(1)
        ->and(NotificationMemory::query()->where('user_id', $other->id)->get()->toArray())->toBe($before);
});

test('muting collection news during a removal does not hide a return after switching it back on', function () {
    $muted = User::factory()->create();
    $optedOut = User::factory()->create();
    $list = MediaList::factory()->collection('tmdb', '2344')->create();
    $bell = Follow::factory()->create(['user_id' => $muted->id, 'list_id' => $list->id]);
    Follow::factory()->create(['user_id' => $optedOut->id, 'list_id' => $list->id]);
    [$film, $other] = MediaItem::factory()->movie()->count(2)->create(['release_date' => today()->addMonth()]);
    $notify = app(NotifyCollectionAdditions::class);
    $arrival = new CollectionSyncResult($list, [$film->id], [], wasCreated: false);
    expect($notify->execute($arrival))->toBe(2);

    $bell->update(['mode' => FollowMode::Mute]);
    $optedOut->forceFill(['preferences' => ['notify_collection_items' => false]])->save();
    expect($notify->execute(new CollectionSyncResult($list, [$other->id], [$film->id], wasCreated: false)))->toBe(0);

    $bell->update(['mode' => FollowMode::Follow]);
    $optedOut->forceFill(['preferences' => ['notify_collection_items' => true]])->save();
    expect($notify->execute($arrival))->toBe(2)
        ->and($notify->execute($arrival))->toBe(0);
    foreach ([$muted, $optedOut] as $user) {
        expect($user->notifications()->get()->pluck('data.media.ref')->all())->toBe([$film->provider_ref, $film->provider_ref]);
    }
});
