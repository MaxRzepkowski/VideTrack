<?php

use App\Accounts\Preferences\UserPreferences;
use App\Integrations\Nuvio\NuvioApp;
use App\Integrations\Stremio\StremioApp;
use App\Integrations\Stremio\StremioWebApp;
use App\Integrations\WatchApps\WatchAppRegistry;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Http::fake([
        '*/tv/1399/season/1/episode/1*' => Http::response(jsonFixture('tmdb/episode')),
        '*/tv/1399/season/1*' => Http::response(jsonFixture('tmdb/season')),
        '*/tv/1399*' => Http::response(jsonFixture('tmdb/tv')),
        '*/movie/603*' => Http::response(jsonFixture('tmdb/movie')),
        ...providerDictionaryFakes(),
    ]);
});

function viewerPlayingIn(?string $app): User
{
    return User::factory()->create(['preferences' => [UserPreferences::WATCH_APP => $app]]);
}

test('the play button stays off until the viewer picks an app', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('movie.details', ['ref' => '603']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('playLink', null));

    $this->actingAs(User::factory()->create())
        ->get(route('season.details', ['ref' => '1399', 'number' => 1]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload->where('playLink', null)));
});

test('a film and a show open in the app the viewer picked', function () {
    $this->actingAs(viewerPlayingIn(StremioApp::CODE))
        ->get(route('movie.details', ['ref' => '603']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('playLink.url', 'stremio:///detail/movie/tt0133093/tt0133093')
            ->where('playLink.app', 'Stremio')
            ->where('playLink.wholeShow', false));

    $this->actingAs(viewerPlayingIn(NuvioApp::CODE))
        ->get(route('show.details', ['ref' => '1399']))
        ->assertInertia(fn (Assert $page) => $page->where('playLink.url', 'nuvio://imdb/series/tt0944947'));
});

test('a season and an episode reach the show by its own ids, once the page asks for them', function () {
    $this->actingAs(viewerPlayingIn(StremioWebApp::CODE))
        ->get(route('season.details', ['ref' => '1399', 'number' => 1]))
        ->assertInertia(fn (Assert $page) => $page
            ->missing('playLink')
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where('playLink.url', 'https://web.stremio.com/#/detail/series/tt0944947?season=1')));

    $this->actingAs(viewerPlayingIn(NuvioApp::CODE))
        ->get(route('episode.details', ['ref' => '1399', 'number' => 1, 'episode' => 1]))
        ->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where('playLink.url', 'nuvio://imdb/series/tt0944947')
                ->where('playLink.wholeShow', true)));
});

test('an app this instance no longer offers leaves the button off', function () {
    $this->actingAs(viewerPlayingIn('gone-app'))
        ->get(route('movie.details', ['ref' => '603']))
        ->assertInertia(fn (Assert $page) => $page->where('playLink', null));
});

test('the setting takes an app on offer, and empty turns the button off', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('settings.preferences.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('watchApps', app(WatchAppRegistry::class)->names()));

    $this->actingAs($user)->patch(route('settings.preferences.update'), [UserPreferences::WATCH_APP => NuvioApp::CODE])->assertSessionHasNoErrors();

    expect($user->refresh()->preferences->resolved()[UserPreferences::WATCH_APP])->toBe(NuvioApp::CODE);

    $this->actingAs($user)->patch(route('settings.preferences.update'), [UserPreferences::WATCH_APP => 'gone-app'])->assertSessionHasErrors(UserPreferences::WATCH_APP);
    $this->actingAs($user)->patch(route('settings.preferences.update'), [UserPreferences::WATCH_APP => ''])->assertSessionHasNoErrors();

    expect($user->refresh()->preferences->resolved()[UserPreferences::WATCH_APP])->toBeNull();
});
