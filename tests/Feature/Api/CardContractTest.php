<?php

use App\Actions\Library\MarkWatched;
use App\Actions\Library\SyncListMembership;
use App\Library\WatchedAt;
use App\Models\Follow;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

// One card, two ways out: what a page receives and what `ui/v1` answers for
// the same title carry the same card fields; the API only adds its own
// (image URLs, the state).

test('a list position carries the same card on the list page and in the API', function () {
    $user = User::factory()->create();
    $episode = episodeOf(makeShowTree([2 => ['2026-01-01']]), 2, 1);
    $list = MediaList::factory()->create(['user_id' => $user->id]);
    app(SyncListMembership::class)->execute($user, $episode, [$list->id]);

    $onPage = $this->actingAs($user)->get(listPage($list))
        ->assertOk()
        ->viewData('page')['props']['items'][0]->media;
    $page = json_decode((string) json_encode($onPage), true);
    $api = $this->getJson(route('ui.lists.show', ['list' => $list->id]))
        ->assertOk()
        ->json('data.items.0.media');

    expect($page['extra']['seasonNumber'])->toBe(2)
        ->and(Arr::only($api, array_keys($page)))->toEqual($page);
});

// Every answer that shows a title as a card shows what the user has done with
// it beside it, as the pages do: a client never has to ask a second time.

dataset('answers with cards', [
    'a list' => [function (): array {
        $user = apiUser(['read']);
        $list = MediaList::factory()->create(['user_id' => $user->id]);
        app(SyncListMembership::class)->execute($user, MediaItem::factory()->movie()->create(), [$list->id]);

        return [route('api.v1.lists.show', ['list' => $list->id]), ['data.items.*.media']];
    }],
    'the calendar' => [function (): array {
        $user = apiUser(['read']);
        $movie = MediaItem::factory()->movie()->create(['release_date' => CarbonImmutable::today()->addDays(3)->toDateString()]);
        Follow::factory()->create(['user_id' => $user->id, 'media_item_id' => $movie->id]);

        return [route('api.v1.calendar'), ['data.*.entries.*.media']];
    }],
    'the countdowns' => [function (): array {
        $user = apiUser(['read']);
        $movie = MediaItem::factory()->movie()->create(['release_date' => CarbonImmutable::today()->addDays(3)->toDateString()]);
        app(SyncListMembership::class)->execute($user, $movie, [$user->watchlist()->id]);

        return [route('api.v1.countdowns'), ['data.*.media']];
    }],
    'up next' => [function (): array {
        $user = apiUser(['read']);
        $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
        app(MarkWatched::class)->execute($user, episodeOf($show, 1, 1), WatchedAt::now());

        return [route('api.v1.up-next'), ['data.*.show', 'data.*.episode']];
    }],
    'a kind of suggestions' => [function (): array {
        $user = apiUser(['read']);
        $movie = MediaItem::factory()->movie()->create(['poster_path' => '/poster.jpg', 'release_date' => '2026-09-01']);
        Follow::factory()->create(['user_id' => $user->id, 'media_item_id' => $movie->id, 'created_at' => '2026-03-14 10:00:00']);

        return [route('api.v1.suggestions.show', ['shelf' => 'released-since-added']), ['data.*.suggestions.*.media']];
    }],
    'the history under a show' => [function (): array {
        $user = apiUser(['read']);
        $show = makeShowTree([1 => ['2020-01-01']]);
        app(MarkWatched::class)->execute($user, episodeOf($show, 1, 1), WatchedAt::now());

        return [route('api.v1.media.history.index', ['type' => 'show', 'ref' => $show->provider_ref]), ['data.*.media']];
    }],
    'a show and its seasons' => [function (): array {
        $next = ['id' => 9001, 'name' => 'Next', 'air_date' => '2026-10-20', 'season_number' => 1, 'episode_number' => 2, 'episode_type' => 'standard'];
        Http::fake(['*/tv/1399*' => Http::response([...jsonFixture('tmdb/tv'), 'next_episode_to_air' => $next]), ...providerDictionaryFakes()]);
        apiUser(['read']);

        return [route('api.v1.media.show', ['type' => 'show', 'ref' => '1399']), ['data', 'data.children.*', 'data.extra.nextEpisodeToAir']];
    }],
]);

test('every card in an answer carries the user state', function (array $answer) {
    [$url, $paths] = $answer;
    $json = $this->getJson($url)->assertOk()->json();

    foreach ($paths as $path) {
        $cards = str_contains($path, '*') ? data_get($json, $path) : [data_get($json, $path)];

        expect($cards)->not->toBeEmpty("No card under {$path}.")
            ->each->toHaveKey('state.watched');
    }
})->with('answers with cards');
