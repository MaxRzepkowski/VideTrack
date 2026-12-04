<?php

use App\Actions\Library\RateItem;
use App\Actions\Media\BuildCreatorCredits;
use App\Catalog\Creators\CreditOrder;
use App\Catalog\Providers\Tmdb\TmdbCreators;
use App\Models\Company;
use App\Models\MediaItem;
use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

/*
 * A creator's titles through the API: the catalogue the creator's page shows,
 * each title once with the caller's state.
 */

/** Keanu Reeves, who also produced The Matrix: two parts on one title. */
function keanuWithTwoPartsOnTheMatrix(): array
{
    $person = jsonFixture('tmdb/person');
    $person['combined_credits']['crew'][] = [
        'id' => 603, 'media_type' => 'movie', 'title' => 'The Matrix', 'job' => 'Producer', 'department' => 'Production',
        'release_date' => '1999-03-30', 'poster_path' => '/matrix-poster.jpg', 'popularity' => 90.5,
    ];

    return $person;
}

test("a person's titles come once each, with every part they had and the caller's state", function () {
    Http::fake(['*/person/6384*' => Http::response(keanuWithTwoPartsOnTheMatrix())]);
    $user = apiUser(['read']);
    app(RateItem::class)->execute($user, MediaItem::factory()->movie()->create(['provider_ref' => '603']), 9);

    $response = $this->getJson('/api/v1/people/tmdb/6384/credits')
        ->assertOk()
        ->assertJsonPath('meta.creator', ['kind' => 'person', 'provider' => 'tmdb', 'ref' => '6384', 'name' => 'Keanu Reeves'])
        ->assertJsonPath('meta.page', 1)
        ->assertJsonPath('meta.hasMore', false)
        ->assertJsonPath('meta.fromLibrary', false);

    // The catalogue's order, most popular first.
    expect(array_column(array_column($response->json('data'), 'media'), 'ref'))->toBe(['245', '603', '245891', '777'])
        ->and($response->json('data.1.credits'))->toBe([
            ['department' => 'acting', 'role' => 'Neo'],
            ['department' => 'production', 'role' => 'Producer'],
        ])
        ->and($response->json('data.1.media.state.rating'))->toBe(9)
        ->and($response->json('data.0.media.state.watched'))->toBeFalse();
});

test("a person's titles are cut to a part and a type, and go in release order on request", function () {
    Http::fake(['*/person/6384*' => Http::response(keanuWithTwoPartsOnTheMatrix())]);
    apiUser(['read']);

    // A title passes on any of its parts and keeps the others.
    $produced = $this->getJson('/api/v1/people/tmdb/6384/credits?department=production')->assertOk()->json('data');

    expect($produced)->toHaveCount(1)
        ->and($produced[0]['media']['ref'])->toBe('603')
        ->and($produced[0]['credits'])->toHaveCount(2);

    // Oldest first; the film without a date yet goes last.
    $byRelease = $this->getJson('/api/v1/people/tmdb/6384/credits?sort='.CreditOrder::Release->value)->assertOk()->json('data');

    expect(array_column(array_column($byRelease, 'media'), 'ref'))->toBe(['603', '245891', '245', '777']);

    $this->getJson('/api/v1/people/tmdb/6384/credits?type=show')->assertOk()->assertJsonPath('data', []);
});

test("an author's books come from the book catalogue", function () {
    enableBooksModule();
    fakeHardcover(['Author' => 'author']);
    apiUser(['read']);

    $response = $this->getJson('/api/v1/people/hardcover/132049/credits')
        ->assertOk()
        ->assertJsonPath('meta.creator.name', 'J.R.R. Tolkien')
        ->assertJsonPath('data.0.media.type', 'book')
        ->assertJsonPath('data.0.media.title', 'The Fellowship of the Ring')
        ->assertJsonPath('data.0.credits.0.department', 'author');

    expect($response->json('data'))->toHaveCount(4);
});

test("a person's titles are paged after the order, the name on every page", function () {
    $person = jsonFixture('tmdb/person');
    $person['combined_credits'] = ['crew' => [], 'cast' => array_map(fn (int $n): array => [
        'id' => 9000 + $n, 'media_type' => 'movie', 'title' => "Film {$n}", 'character' => 'Self',
        'release_date' => sprintf('%d-01-01', 2100 - $n), 'popularity' => (float) $n,
    ], range(1, BuildCreatorCredits::PERSON_PAGE_SIZE + 5))];
    Http::fake(['*/person/6384*' => Http::response($person)]);
    apiUser(['read']);

    $first = $this->getJson('/api/v1/people/tmdb/6384/credits?sort=release')
        ->assertOk()
        ->assertJsonPath('meta.hasMore', true)
        ->assertJsonCount(BuildCreatorCredits::PERSON_PAGE_SIZE, 'data');

    // Sorted before paging: the oldest film of all opens the first page.
    expect($first->json('data.0.media.ref'))->toBe((string) (9000 + BuildCreatorCredits::PERSON_PAGE_SIZE + 5));

    $this->getJson('/api/v1/people/tmdb/6384/credits?sort=release&page=2')
        ->assertOk()
        ->assertJsonPath('meta.hasMore', false)
        ->assertJsonPath('meta.creator.name', 'Keanu Reeves')
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('data.4.media.ref', '9001');
});

test("a studio's titles come a chunk at a time while the catalogue holds more", function () {
    // A catalogue two discover pages longer than a chunk: one more chunk, holding those two pages of films and of shows.
    $chunk = TmdbCreators::CATALOGUE_PAGES_PER_CHUNK;
    Http::fake([
        '*/company/41077*' => Http::response(['id' => 41077, 'name' => 'A24']),
        '*/discover/movie*' => fakeDiscover($chunk + 2),
        '*/discover/tv*' => fakeDiscover($chunk + 2),
    ]);
    apiUser(['read']);

    $this->getJson('/api/v1/companies/tmdb/41077/credits')
        ->assertOk()
        ->assertJsonPath('meta.creator.name', 'A24')
        ->assertJsonPath('meta.hasMore', true)
        ->assertJsonPath('data.0.roles', ['studio'])
        ->assertJsonCount(2 * $chunk, 'data');

    $second = $this->getJson('/api/v1/companies/tmdb/41077/credits?page=2')
        ->assertOk()
        ->assertJsonPath('meta.page', 2)
        ->assertJsonPath('meta.creator.name', null)
        ->assertJsonPath('meta.hasMore', false);

    expect(array_column(array_column($second->json('data'), 'media'), 'ref'))
        ->toEqualCanonicalizing(array_map('strval', [1001 + $chunk, 1002 + $chunk, 2001 + $chunk, 2002 + $chunk]));

    $this->getJson('/api/v1/companies/tmdb/41077/credits?page=2&type=show')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.media.type', 'show');
});

test('a game a studio both developed and published comes once, with both roles', function () {
    enableGamesModule();
    Http::fake(['*/multiquery' => Http::response(igdbCompanyPage(jsonFixture('igdb/company'), rated: [
        [
            'id' => 7346, 'name' => 'The Legend of Zelda: Breath of the Wild', 'first_release_date' => 1488499200, 'game_type' => 0,
            'involved_companies' => [['company' => ['id' => 70], 'developer' => true, 'publisher' => true]],
        ],
        [
            'id' => 1234, 'name' => 'Super Mario Odyssey', 'first_release_date' => 1508976000, 'game_type' => 0,
            'involved_companies' => [['company' => ['id' => 70], 'developer' => false, 'publisher' => true]],
        ],
    ]))]);
    apiUser(['read']);

    $this->getJson('/api/v1/companies/igdb/70/credits')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.media.ref', '7346')
        ->assertJsonPath('data.0.roles', ['developer', 'publisher'])
        ->assertJsonPath('data.0.category', 'game');

    // Picked by one role, the title still says all it had.
    $this->getJson('/api/v1/companies/igdb/70/credits?role=developer')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.roles', ['developer', 'publisher']);
});

test("a network's shows come from its own address", function () {
    Http::fake([
        '*/network/49*' => Http::response(['id' => 49, 'name' => 'HBO']),
        '*/discover/tv*' => fakeDiscover(3),
    ]);
    apiUser(['read']);

    $this->getJson('/api/v1/networks/tmdb/49/credits')
        ->assertOk()
        ->assertJsonPath('meta.creator', ['kind' => 'network', 'provider' => 'tmdb', 'ref' => '49', 'name' => 'HBO'])
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.media.type', 'show')
        ->assertJsonPath('data.0.roles', ['network']);
});

test('a filter of the other kind of creator is refused, not ignored', function (string $url, string $field) {
    apiUser(['read']);

    $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors($field);

    Http::assertNothingSent();
})->with([
    'a role on a person' => ['/api/v1/people/tmdb/6384/credits?role=studio', 'role'],
    'a part on a studio' => ['/api/v1/companies/tmdb/41077/credits?department=acting', 'department'],
    'an order on a network' => ['/api/v1/networks/tmdb/49/credits?sort=release', 'sort'],
    'a type this instance does not serve' => ['/api/v1/people/tmdb/6384/credits?type=nonsense', 'type'],
]);

test('a creator nothing here serves is not found', function () {
    apiUser(['read']);

    $this->getJson('/api/v1/people/nope/6384/credits')->assertNotFound();
    $this->getJson('/api/v1/networks/nope/49/credits?page=2')->assertNotFound();
});

test('a studio in the library answers from it while the catalogue is down, and says so', function () {
    Http::fake(['*' => Http::response([], 500)]);
    Company::factory()->create(['provider_ref' => '420', 'name' => 'Marvel Studios']);
    apiUser(['read']);

    $this->getJson('/api/v1/companies/tmdb/420/credits')
        ->assertOk()
        ->assertJsonPath('meta.creator.name', 'Marvel Studios')
        ->assertJsonPath('meta.fromLibrary', true);
});

test('a creator the library does not hold fails with the catalogue', function () {
    Http::fake(['*' => Http::response([], 500)]);
    apiUser(['read']);

    $this->getJson('/api/v1/people/tmdb/6384/credits')->assertServiceUnavailable();
    $this->getJson('/api/v1/companies/tmdb/41077/credits?page=2')->assertServiceUnavailable();
});

test("a person's adult films keep to the caller's setting, as on the page", function (string $level, bool $shown) {
    $person = jsonFixture('tmdb/person');
    $person['combined_credits']['cast'][] = ['id' => 777001, 'media_type' => 'movie', 'title' => 'Adult Feature', 'adult' => true, 'release_date' => '2010-01-01', 'popularity' => 1.0];
    Http::fake(['*/person/6384*' => Http::response($person)]);
    Sanctum::actingAs(User::factory()->create(['preferences' => ['mature_content' => ['tmdb' => $level]]]), ['read']);

    $refs = array_column(array_column($this->getJson('/api/v1/people/tmdb/6384/credits')->assertOk()->json('data'), 'media'), 'ref');

    expect(in_array('777001', $refs, true))->toBe($shown);
})->with([
    'adult titles hidden' => ['suggestive', false],
    'everything' => ['adult', true],
]);

test('reading a catalogue stores nothing', function () {
    Http::fake(['*/person/6384*' => Http::response(jsonFixture('tmdb/person'))]);
    apiUser(['read']);

    $this->getJson('/api/v1/people/tmdb/6384/credits')->assertOk();

    expect(MediaItem::query()->count())->toBe(0)
        ->and(Person::query()->count())->toBe(0);
});

test('a token without read is refused', function () {
    apiUser([]);

    $this->getJson('/api/v1/people/tmdb/6384/credits')->assertForbidden();
});

test('the catalogue reads share the pages\' provider budget', function (string $name) {
    expect(Route::getRoutes()->getByName("api.v1.{$name}")?->gatherMiddleware())->toContain('throttle:providers');
})->with(['people.credits.index', 'companies.credits.index', 'networks.credits.index']);
