<?php

use App\Enums\FollowMode;
use App\Models\Follow;
use App\Models\MediaList;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

test('whoever follows a collection hears once that it is gone from its source, with the parts it held', function () {
    Http::fake(matrixSequence(null));
    $follower = User::factory()->create();
    $muted = User::factory()->create();
    $quiet = User::factory()->create(['preferences' => ['notify_removals' => false]]);
    $list = openMatrix($follower);
    followCollection($follower, $list, FollowMode::Follow);
    followCollection($muted, $list, FollowMode::Mute);
    followCollection($quiet, $list, FollowMode::Follow);

    runRefresh();

    /** @var DatabaseNotification $notification */
    $notification = $follower->notifications()->sole();

    expect($notification->data['event'])->toBe('collection_removed')
        ->and($notification->data['collectionTitle'])->toBe('The Matrix Collection')
        ->and(array_column($notification->data['items'], 'title'))->toBe(['The Matrix', 'The Matrix Reloaded'])
        ->and($muted->notifications()->count())->toBe(0)
        ->and($quiet->notifications()->count())->toBe(0)
        // The list and the bells it put on its parts went with it.
        ->and(MediaList::query()->whereKey($list->id)->exists())->toBeFalse()
        ->and(Follow::query()->count())->toBe(0);

    runRefresh();

    expect($follower->notifications()->count())->toBe(1);
});

test('a collection nobody follows goes without a word', function () {
    Http::fake(matrixSequence(null));
    $user = User::factory()->create();
    openMatrix($user);

    runRefresh();

    expect(MediaList::query()->collections()->count())->toBe(0)
        ->and(DatabaseNotification::query()->count())->toBe(0);
});

test('the notification page of a gone collection says what became of its titles', function () {
    Http::fake(matrixSequence(null));
    $user = User::factory()->create();
    followCollection($user, openMatrix($user), FollowMode::Follow);
    runRefresh();

    $this->actingAs($user)
        ->get(route('notifications.show', ['notification' => $user->notifications()->sole()->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('NotificationDetails')->where('notification.title', 'The Matrix Collection is no longer available at its data source'));
});

test('a gone collection stored without its name leaves the notifications list readable', function () {
    Http::fake(matrixSequence(null));
    $user = User::factory()->create();
    followCollection($user, openMatrix($user), FollowMode::Follow);
    runRefresh();
    $notification = $user->notifications()->sole();
    $notification->update(['data' => Arr::except($notification->data, 'collectionTitle')]);

    $this->actingAs($user)
        ->getJson(route('notifications.feed'))
        ->assertOk()
        ->assertSee('A collection is no longer available at its data source');
    $this->actingAs($user)->get(route('notifications.index'))->assertOk();
});

test('a followed collection with no parts left goes without a word', function () {
    $user = User::factory()->create();
    $list = MediaList::factory()->collection('tmdb', '999')->create(['title' => 'Empty Saga']);
    followCollection($user, $list, FollowMode::Follow);
    Http::fake(['*' => Http::response(['status_code' => 34], 404)]);

    runRefresh();

    expect(MediaList::query()->whereKey($list->id)->exists())->toBeFalse()
        ->and($user->notifications()->count())->toBe(0);
});
