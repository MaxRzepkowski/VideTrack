<?php

use App\Models\User;
use App\Tasks\Attention\AttentionRegistry;
use App\Tasks\Attention\Data\PageVisit;
use App\Tasks\Maintenance\CheckLevel;
use App\Tasks\Updates\UpdateCheck;
use App\Tasks\Updates\UpdateState;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Sleep::fake();
    config([
        'tracker.version' => '0.6.0',
        'tracker.source_url' => 'https://github.com/example/videtrack',
        'tracker.check_for_updates' => true,
    ]);
});

test('every account opens About in the settings, which says what it knows without asking anyone', function (bool $admin) {
    Http::preventStrayRequests();
    Queue::fake();
    $user = $admin ? User::factory()->admin()->create() : User::factory()->create();

    $this->actingAs($user)
        ->get(route('settings.about.show'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/About')
            ->has('dataSources')
            ->where('versionStatus', ['version' => '0.6.0', 'state' => UpdateState::Unchecked->value, 'latest' => null, 'url' => null, 'checkedAt' => null]));

    Queue::assertNothingPushed();
})->with(['an account' => false, 'the admin' => true]);

test('the page asks for the newest release itself and is answered with what GitHub said', function () {
    Http::fake(['api.github.com/*' => Http::response(['tag_name' => 'v0.7.0'])]);

    $this->actingAs(User::factory()->create())
        ->postJson(route('settings.about.check-for-updates'))
        ->assertOk()
        ->assertJsonPath('data.state', UpdateState::Behind->value)
        ->assertJsonPath('data.latest', '0.7.0')
        ->assertJsonPath('data.url', 'https://github.com/example/videtrack/releases/tag/v0.7.0');

    $this->get(route('settings.about.show'))->assertInertia(fn (Assert $page) => $page->where('versionStatus.state', UpdateState::Behind->value));
});

test('a newer release About found waits among what needs the admin, as a warning that raises no banner', function () {
    Http::fake(['api.github.com/*' => Http::response(['tag_name' => 'v0.7.0'])]);
    $visit = new PageVisit(config()->string('app.url'));
    $problemsBefore = app(AttentionRegistry::class)->problemCount($visit);
    app(UpdateCheck::class)->check();

    $this->actingAs(User::factory()->admin()->create())
        ->get(route('settings.instance.index'))
        // Among whatever else the test machine needs (a storage link, say): the list is not this source's alone.
        ->assertInertia(fn (Assert $page) => $page->where('attention', fn (Collection $items): bool => $items->contains([
            'level' => CheckLevel::Warning->value,
            'title' => 'Version 0.7.0 is available',
            'details' => [],
            'since' => null,
            'link' => ['label' => 'What’s new', 'url' => 'https://github.com/example/videtrack/releases/tag/v0.7.0'],
        ])));
    Http::assertSentCount(1);

    expect(app(AttentionRegistry::class)->problemCount($visit))->toBe($problemsBefore);
});

test('the old address leads to the tab for good', function () {
    $this->actingAs(User::factory()->create())
        ->get('/about')
        ->assertStatus(301)
        ->assertRedirect(route('settings.about.show'));
});

test('a guest is sent to sign in, and may not make the instance ask', function () {
    $this->get(route('settings.about.show'))->assertRedirect(route('login'));
    $this->postJson(route('settings.about.check-for-updates'))->assertUnauthorized();
});

/** The names the About page credits, in its order. */
function creditedNames(Assert $page): array
{
    return array_column($page->toArray()['props']['dataSources'], 'name');
}

const ALWAYS_CREDITED = ['The Movie Database (TMDB)', 'JustWatch'];

const ALWAYS_LAST = ['TVmaze', 'Wikidata'];

test('the about page credits the data sources every instance uses', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('settings.about.show'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => expect(creditedNames($page->component('settings/About')))
            ->toBe([...ALWAYS_CREDITED, ...ALWAYS_LAST]));
});

test('about credits only enabled optional modules', function (string $enable, string $source) {
    $enable();

    $this->actingAs(User::factory()->create())
        ->get(route('settings.about.show'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => expect(creditedNames($page))->toBe([...ALWAYS_CREDITED, $source, ...ALWAYS_LAST]));
})->with([
    'games' => ['enableGamesModule', 'IGDB'],
    'books' => ['enableBooksModule', 'Hardcover'],
    'manga' => ['enableMangaModule', 'MyAnimeList'],
    'comics' => ['enableComicsModule', 'Comic Vine'],
]);

test('about includes all enabled data sources in display order', function () {
    enableGamesModule();
    enableBooksModule();
    enableMangaModule();
    enableComicsModule();

    $this->actingAs(User::factory()->create())
        ->get(route('settings.about.show'))
        ->assertInertia(fn (Assert $page) => expect(creditedNames($page))
            ->toBe([...ALWAYS_CREDITED, 'IGDB', 'Hardcover', 'MyAnimeList', 'Comic Vine', ...ALWAYS_LAST]));
});

test('a credit reads in the reader language and names its licence', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('settings.about.show'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('dataSources.0.notices.0', __('app.this_product_uses_the_tmdb_api'))
            ->where('dataSources.0.logo', '/images/tmdb.svg')
            ->where('dataSources.2.licenseName', 'CC BY-SA'));
});
