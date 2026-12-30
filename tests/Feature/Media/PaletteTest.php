<?php

use App\Actions\Library\MarkWatched;
use App\Actions\Library\RateItem;
use App\Actions\Library\SetFavorite;
use App\Actions\Library\SetFollow;
use App\Actions\Library\SetMediaStatus;
use App\Actions\Library\SyncListMembership;
use App\Catalog\Data\LocalizedTitle;
use App\Catalog\Data\MediaSummary;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderRegistry;
use App\Enums\FollowMode;
use App\Enums\MediaUserStatus;
use App\Http\Controllers\Media\PaletteController;
use App\Library\RecentViews;
use App\Library\WatchedAt;
use App\Models\Follow;
use App\Models\ListItem;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\Person;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

function paletteView(string $type, string $ref, string $title): MediaSummary
{
    return new MediaSummary(type: $type, ref: $ref, provider: 'tmdb', title: $title, posterPath: "/{$ref}.jpg");
}

/** A title in the user's library: persisted and watched by them. */
function watchedByUser(User $user, string $title): MediaItem
{
    $movie = MediaItem::factory()->movie()->create(['title' => $title]);

    app(MarkWatched::class)->execute($user, $movie, WatchedAt::at(CarbonImmutable::parse('2026-01-01')));

    return $movie;
}

test('the palette endpoint is closed to guests', function () {
    $this->get(route('palette'))->assertRedirect(route('login'));
});

test('an empty query answers with the history head', function () {
    $user = User::factory()->create();
    $views = app(RecentViews::class);

    $viewed = PaletteController::LIMIT + 2;

    foreach (range(1, $viewed) as $i) {
        $this->travel(1)->minutes();
        $views->record($user, paletteView('movie', (string) $i, "Movie {$i}"));
    }

    $response = $this->actingAs($user)->getJson(route('palette'))->assertOk();

    // Newest first, and the tail past the limit is cut.
    expect($response->json('results'))->toBe([])
        ->and(collect($response->json('recent'))->pluck('ref')->all())
        ->toBe(array_map(strval(...), range($viewed, 3)));
});

test('the history is scoped to the asking user', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $views = app(RecentViews::class);

    $views->record($user, paletteView('movie', '603', 'The Matrix'));
    $views->record($other, paletteView('movie', '11', 'Star Wars'));

    $response = $this->actingAs($user)->getJson(route('palette'))->assertOk();

    expect(collect($response->json('recent'))->pluck('ref')->all())->toBe(['603']);
});

test('a term sent as a list is no term, so the palette opens on the history', function () {
    $user = User::factory()->create();
    app(RecentViews::class)->record($user, paletteView('movie', '603', 'The Matrix'));

    $this->actingAs($user)
        ->getJson(route('palette', ['q' => ['x']]))
        ->assertOk()
        ->assertJsonPath('recent.0.ref', '603');
});

test('a query searches the local library and never calls a provider', function () {
    Http::fake();

    $user = User::factory()->create();
    $movie = watchedByUser($user, 'The Matrix');

    $response = $this->actingAs($user)->getJson(route('palette', ['q' => 'matr']))->assertOk();

    expect($response->json('recent'))->toBe([])
        // A whole summary, the same shape as every other card's.
        ->and($response->json('results.0'))->toMatchArray([
            'type' => 'movie',
            'ref' => $movie->provider_ref,
            'provider' => 'tmdb',
            'title' => 'The Matrix',
            'year' => $movie->year,
            'posterPath' => $movie->poster_path,
        ]);

    Http::assertNothingSent();
});

test('a title nobody tracks stays out of the palette', function () {
    $user = User::factory()->create();

    watchedByUser($user, 'The Matrix');
    // Persisted (someone browsed to it) but linked to no user.
    MediaItem::factory()->movie()->create(['title' => 'Matrix Revolutions']);

    $response = $this->actingAs($user)->getJson(route('palette', ['q' => 'matrix']))->assertOk();

    expect(collect($response->json('results'))->pluck('title')->all())->toBe(['The Matrix']);
});

test('another account library is not searchable', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    watchedByUser($other, 'The Matrix');

    $response = $this->actingAs($user)->getJson(route('palette', ['q' => 'matrix']))->assertOk();

    expect($response->json('results'))->toBe([]);
});

test('every kind of link counts as being in the library', function (string $link) {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create(['title' => 'The Matrix']);

    match ($link) {
        'play' => app(MarkWatched::class)->execute($user, $movie, WatchedAt::at(CarbonImmutable::parse('2026-01-01'))),
        'rating' => app(RateItem::class)->execute($user, $movie, 8),
        'favorite' => app(SetFavorite::class)->execute($user, $movie, true),
        'list' => app(SyncListMembership::class)->execute($user, $movie, [$user->watchlist()->id]),
        'status' => app(SetMediaStatus::class)->execute($user, $movie, MediaUserStatus::OnHold),
        'follow' => app(SetFollow::class)->execute($user, $movie, FollowMode::Follow),
    };

    $response = $this->actingAs($user)->getJson(route('palette', ['q' => 'matrix']))->assertOk();

    expect($response->json('results'))->toHaveCount(1);
})->with(['play', 'rating', 'favorite', 'list', 'status', 'follow']);

test('seasons and episodes never surface, only the show', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $show->update(['title' => 'Matrix Chronicles']);
    $show->children()->firstOrFail()->update(['title' => 'Matrix Chronicles season 1']);

    app(MarkWatched::class)->execute($user, $show, WatchedAt::at(CarbonImmutable::parse('2026-01-01')));

    $response = $this->actingAs($user)->getJson(route('palette', ['q' => 'matrix']))->assertOk();

    expect(collect($response->json('results'))->pluck('title')->all())->toBe(['Matrix Chronicles']);
});

test('a show held only through a part of it is found, and only by whoever holds it', function (Closure $hold) {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01']]);
    $show->update(['title' => 'Matrix Chronicles']);
    $season = $show->children()->firstOrFail();
    $found = fn (User $asking): array => array_column($this->actingAs($asking)->getJson(route('palette', ['q' => 'matrix']))->assertOk()->json('results'), 'ref');

    $hold($user, $season, $season->children()->firstOrFail());

    expect($found($user))->toBe([$show->provider_ref])
        ->and($found(User::factory()->create()))->toBe([]);
})->with([
    'an episode watched' => [fn (User $user, MediaItem $season, MediaItem $episode) => app(MarkWatched::class)->execute($user, $episode, WatchedAt::at(CarbonImmutable::parse('2026-01-01')))],
    'an episode rated' => [fn (User $user, MediaItem $season, MediaItem $episode) => app(RateItem::class)->execute($user, $episode, 8)],
    'an episode among the favorites' => [fn (User $user, MediaItem $season, MediaItem $episode) => app(SetFavorite::class)->execute($user, $episode, true)],
    'a season on a list' => [fn (User $user, MediaItem $season) => app(SyncListMembership::class)->execute($user, $season, [$user->watchlist()->id])],
]);

test('a title only a followed creator rang for, or only a collection lists, is not the user\'s yet', function () {
    $user = User::factory()->create();
    $backed = MediaItem::factory()->movie()->create(['title' => 'Matrix by a followed director']);
    $follow = Follow::factory()->for($user)->create(['media_item_id' => $backed->id]);
    $follow->viaPeople()->attach(Person::factory()->create());
    $collected = MediaItem::factory()->movie()->create(['title' => 'Matrix of a collection']);
    ListItem::factory()->create(['list_id' => MediaList::factory()->collection('tmdb', '10')->create()->id, 'media_item_id' => $collected->id]);

    $this->actingAs($user)->getJson(route('palette', ['q' => 'matrix']))->assertOk()->assertJsonPath('results', []);
});

test('prefix matches come before matches inside the title', function () {
    $user = User::factory()->create();

    watchedByUser($user, 'Dual Matrix');
    watchedByUser($user, 'Matrix Reloaded');

    $response = $this->actingAs($user)->getJson(route('palette', ['q' => 'matrix']))->assertOk();

    expect(collect($response->json('results'))->pluck('title')->all())->toBe(['Matrix Reloaded', 'Dual Matrix']);
});

test('results are cut to the palette limit', function () {
    $user = User::factory()->create();

    foreach (range(1, PaletteController::LIMIT + 4) as $i) {
        watchedByUser($user, "Matrix {$i}");
    }

    $response = $this->actingAs($user)->getJson(route('palette', ['q' => 'matrix']))->assertOk();

    expect($response->json('results'))->toHaveCount(PaletteController::LIMIT);
});

test('a wildcard typed into the box is a literal', function () {
    $user = User::factory()->create();

    watchedByUser($user, '100% Wolf');
    watchedByUser($user, 'The Matrix');

    $response = $this->actingAs($user)->getJson(route('palette', ['q' => '100%']))->assertOk();

    expect(collect($response->json('results'))->pluck('title')->all())->toBe(['100% Wolf']);
});

test('a query finds the lists it names: the viewer\'s own first, then the collections, never someone else\'s', function () {
    $user = User::factory()->create(['username' => 'alex']);
    $weekend = MediaList::factory()->for($user)->create(['title' => 'Weekend films']);
    MediaList::factory()->for($user)->create(['title' => 'Comfort shows']);
    MediaList::factory()->create(['title' => 'Weekend picks of someone else']);
    $saga = MediaList::factory()->collection('tmdb', '119')->create(['title' => 'The Weekend Saga']);

    $lists = $this->actingAs($user)->getJson(route('palette', ['q' => 'weekend']))->assertOk()->json('lists');

    expect($lists)->toBe([
        ['id' => $weekend->id, 'title' => 'Weekend films', 'href' => route('users.lists.show', ['user' => 'alex', 'list' => $weekend->id], absolute: false), 'itemCount' => 0, 'isCollection' => false],
        ['id' => $saga->id, 'title' => 'The Weekend Saga', 'href' => route('collections.show', ['provider' => 'tmdb', 'ref' => '119'], absolute: false), 'itemCount' => 0, 'isCollection' => true],
    ]);
});

test('the Backlog is found by the name it shows, and an empty query offers no lists', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->getJson(route('palette', ['q' => 'backl']))
        ->assertJsonPath('lists.0.id', $user->watchlist()->id)
        ->assertJsonPath('lists.0.title', 'Backlog');

    $this->actingAs($user)->getJson(route('palette'))->assertJsonPath('lists', []);
});

test('the lists the palette offers stay within its limit, the viewer\'s own taking the room first', function () {
    $user = User::factory()->create();
    MediaList::factory()->for($user)->count(PaletteController::LIMIT)->create(['title' => 'Saga night']);
    MediaList::factory()->collection('tmdb', '10')->create(['title' => 'Saga collection']);

    $lists = $this->actingAs($user)->getJson(route('palette', ['q' => 'saga']))->json('lists');

    expect($lists)->toHaveCount(PaletteController::LIMIT)
        ->and(array_column($lists, 'isCollection'))->not->toContain(true);
});

test('a prefix in either name outranks a match inside the displayed name', function () {
    $user = User::factory()->create(['locale' => 'pl']);
    watchedByUser($user, 'A łowca');
    watchedByUser($user, 'Łowca')->update(['localized_titles' => ['pl' => new LocalizedTitle('Tropiciel')]]);
    watchedByUser($user, 'Hunter')->update(['localized_titles' => ['pl' => new LocalizedTitle('Łowca 2')]]);

    $items = $this->actingAs($user)->getJson(route('palette', ['q' => 'łOWCA']))->assertOk()->json('results');
    expect(array_column($items, 'title'))->toBe(['Łowca 2', 'Tropiciel', 'A łowca']);
});

test('a collection matches a literal query and follows the reader alphabet', function () {
    $user = User::factory()->create(['locale' => 'pl']);
    foreach (['Mumia_Świat', 'Łowca_Świat', 'Lato_Świat', 'Inny Świat'] as $index => $title) {
        MediaList::factory()->collection('tmdb', (string) ($index + 1))->create(['title' => $title]);
    }

    $lists = $this->actingAs($user)->getJson(route('palette', ['q' => '_świat']))->assertOk()->json('lists');
    expect(array_column($lists, 'title'))->toBe(['Lato_Świat', 'Łowca_Świat', 'Mumia_Świat']);
});

test('titles from a disabled module leave room for reachable results and return when enabled', function () {
    $user = User::factory()->create();
    $list = $user->watchlist();
    placeOnList($list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => 'The Matrix'])->id]);
    foreach (range(1, PaletteController::LIMIT) as $number) {
        placeOnList($list, ['media_item_id' => MediaItem::factory()->game()->create(['title' => "Matrix Game {$number}"])->id]);
    }

    $find = fn () => $this->actingAs($user)->getJson(route('palette', ['q' => 'matrix']))->assertOk()->json('results');
    expect(array_column($find(), 'type'))->toBe(['movie']);

    enableGamesModule();
    app()->forgetInstance(MediaTypeRegistry::class);
    app()->forgetInstance(ProviderRegistry::class);
    expect(array_column($find(), 'type'))->toBe(array_fill(0, PaletteController::LIMIT, 'game'));
});
