<?php

use App\Actions\Library\AddToList;
use App\Actions\Library\LogProgress;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\SetFollow;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderRegistry;
use App\Enums\FollowMode;
use App\Enums\MediaUserStatus;
use App\Library\Data\ListTarget;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use Illuminate\Support\Facades\Http;

// An instance can switch a module off (phpunit.xml leaves IGDB without keys,
// so games are not served here) while libraries still hold its titles. Those
// titles wait for the module to return; the pages around them go on.

test('the pages that read a library go on past the titles of a module switched off', function (string $route) {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create(['runtime' => 120]);

    Play::factory()->create(['user_id' => $user->id, 'media_item_id' => $movie->id]);
    Play::factory()->create(['user_id' => $user->id, 'media_item_id' => MediaItem::factory()->game()->create()->id]);
    MediaUserState::factory()->create(['user_id' => $user->id, 'status' => MediaUserStatus::OnHold]);
    projectLibrary($user);

    $this->actingAs($user)
        ->get(route($route, ['user' => $user->username]))
        ->assertOk();
})->with(['dashboard', 'users.progress', 'users.history']);

test('games survive a module restart and a full rebuild with their list, bell, progress and settings intact', function () {
    $restart = function (bool $enabled) {
        if ($enabled) {
            enableGamesModule();
        } else {
            config(['tracker.igdb.client_id' => null, 'tracker.igdb.client_secret' => null]);
        }

        // A new worker resolves both registries and the projector with the same configuration.
        app()->forgetScopedInstances();
        app()->forgetInstance(MediaTypeRegistry::class);
        app()->forgetInstance(ProviderRegistry::class);
        expect(app(MediaTypeRegistry::class)->has('game'))->toBe($enabled)
            ->and(app(ProviderRegistry::class)->has('igdb'))->toBe($enabled);
    };

    $restart(true);
    $user = User::factory()->create(['preferences' => ['type_sources' => ['game' => ['notifications' => ['followed']]]]]);
    $list = MediaList::factory()->for($user)->create();
    $game = MediaItem::factory()->game()->create(['title' => 'Winter Tide']);
    app(AddToList::class)->execute($user, $list, ListTarget::item($game->id));
    app(SetFollow::class)->execute($user, $game, FollowMode::Follow);
    app(LogProgress::class)->execute($user, $game, 90, null);

    $read = function () use ($user, $list, $game) {
        projectLibrary($user);
        $get = fn (string $path) => $this->actingAs($user)->get($path)->assertOk()->inertiaProps();
        $results = $this->actingAs($user)->getJson(route('palette', ['q' => $game->title]))->assertOk()->json('results');
        $items = $get(listPage($list));
        $settings = $get(route('settings.tracking.edit'));
        $following = $get(route('follows.index'));
        $progress = $get(route('users.progress', ['user' => $user->username]));

        return [
            'results' => array_column($results, 'ref'),
            'list' => data_get($items, 'items.*.media.ref'),
            'following' => data_get($following, 'entries.*.media.ref'),
            'types' => array_column($settings['types'], 'type'),
            'progress' => data_get($progress, 'entries.*.progress'),
            'backup' => backupOf($user->refresh()),
        ];
    };

    $before = $read();
    expect($before['results'])->toBe([$game->provider_ref])
        ->and($before['list'])->toBe([$game->provider_ref])
        ->and($before['following'])->toBe([$game->provider_ref])
        ->and($before['types'])->toContain('game')
        ->and($before['progress'])->toBe([90]);

    $restart(false);
    $off = $read();
    expect($off['results'])->toBe([])
        ->and($off['types'])->not->toContain('game')
        ->and($off['progress'])->toBe([])
        ->and($off['list'])->toBe($before['list'])
        ->and($off['following'])->toBe($before['following'])
        ->and($off['backup'])->toBe($before['backup']);

    $movie = MediaItem::factory()->movie()->create(['title' => 'Summer Sky']);
    app(MarkWatched::class)->execute($user, $movie, WatchedAt::now());
    $plays = backupOf($user)['plays'];
    expect(array_column($plays, 'ref'))->toBe([$movie->provider_ref]);
    $restart(true);
    $before['backup']['plays'] = $plays;
    expect($read())->toBe($before);
    Http::assertNothingSent();
});
