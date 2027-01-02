<?php

use App\Actions\Library\AddToList;
use App\Actions\Library\CreateList;
use App\Actions\Library\DropAttempt;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\RateItem;
use App\Actions\Library\StartRewatch;
use App\Library\Data\ListTarget;
use App\Library\Events\PlayRecorded;
use App\Library\HistoryGrouping;
use App\Library\ListAddOutcome;
use App\Library\MutationSource;
use App\Library\RatingScale;
use App\Library\WatchedAt;
use App\Models\CatalogEvent;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\Play;
use App\Models\Rating;
use App\Models\User;
use App\Models\WatchCycle;
use App\Notifications\MediaEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/*
 * Each tool over HTTP, the way an assistant calls it: through the token's
 * middleware, into API v1, answering compact.
 */

// Reading

test('search answers a few compact cards: no pictures, nothing empty', function () {
    Http::fake(['*/search/multi*' => Http::response(jsonFixture('tmdb/search'))]);
    apiUser(['read']);

    $response = mcpTool('search', ['query' => 'matrix', 'type' => 'movie', 'limit' => 1])
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.data.0.title', 'The Matrix')
        ->assertJsonPath('result.structuredContent.data.0.ref', '603')
        ->assertJsonPath('result.structuredContent.meta.total', 2);

    $card = $response->json('result.structuredContent.data.0');

    expect($response->json('result.structuredContent.data'))->toHaveCount(1)
        ->and($card)->not->toHaveKeys(['posterPath', 'posterUrl', 'backdropUrl'])
        // Nobody touched it: no state at all, a missing flag is false.
        ->and($card)->not->toHaveKey('state');
});

test('search finds people too, in their own catalog', function () {
    Http::fake(['*/search/person*' => Http::response(['page' => 1, 'total_pages' => 1, 'results' => [
        ['id' => 6384, 'name' => 'Keanu Reeves', 'profile_path' => '/keanu.jpg', 'known_for_department' => 'Acting'],
    ]])]);
    apiUser(['read']);

    mcpTool('search', ['query' => 'keanu', 'type' => 'person'])
        ->assertJsonPath('result.structuredContent.data.0.title', 'Keanu Reeves')
        ->assertJsonPath('result.structuredContent.data.0.ref', '6384');
});

test('search says the catalog could not answer instead of finding nothing', function () {
    Http::fake(['*/search/multi*' => Http::response([], 503)]);
    apiUser(['read']);

    expect(mcpRefusal(mcpTool('search', ['query' => 'matrix'])))->toBe(__('mcp.the_catalog_could_not_answer'));
});

test('many titles are checked in one call, by name and year', function () {
    Http::fake(['*/search/multi*' => Http::response(jsonFixture('tmdb/search'))]);
    $user = apiUser(['read']);
    $matrix = MediaItem::factory()->movie()->create(['provider_ref' => '603', 'title' => 'The Matrix']);
    app(RateItem::class)->execute($user, $matrix, 9);

    $checked = mcpTool('check_titles', ['titles' => [
        ['title' => 'the matrix', 'type' => 'movie', 'year' => 2000],
        ['title' => 'The Matrix', 'type' => 'movie', 'year' => 1970],
    ]])->json('result.structuredContent.data');

    // A year off is the same film: a premiere and a release straddle New Year.
    expect($checked[0]['media']['ref'])->toBe('603')
        ->and($checked[0]['media']['posterUrl'])->toStartWith('https://')
        ->and($checked[0]['media']['state']['rating'])->toBe(9)
        // Thirty years off is not.
        ->and($checked[1])->not->toHaveKey('media');
});

test('titles are found by their ids at other catalogs, each with every id it goes by', function () {
    Http::fake([
        '*/find/tt0133093?*' => Http::response(['movie_results' => [['id' => 603]]]),
        '*/find/tt0000001?*' => Http::response(['movie_results' => []]),
        '*/movie/603*' => Http::response(jsonFixture('tmdb/movie')),
        ...providerDictionaryFakes(),
    ]);
    apiUser(['read']);

    $found = mcpTool('find_by_ids', ['ids' => [
        ['source' => 'imdb', 'id' => 'tt0133093', 'type' => 'movie'],
        ['source' => 'imdb', 'id' => 'tt0000001', 'type' => 'movie'],
    ]])->json('result.structuredContent.data');

    expect($found[0]['media']['ref'])->toBe('603')
        // A title asked for by its id keeps its own pictures, as one read in full does.
        ->and($found[0]['media']['posterUrl'])->toStartWith('https://')
        ->and($found[0]['media'])->not->toHaveKey('posterPath')
        ->and($found[0]['ids']['wikidata'])->toBe('Q83495')
        // Found nowhere: nothing but what was asked.
        ->and($found[1])->toBe(['source' => 'imdb', 'id' => 'tt0000001', 'type' => 'movie']);
});

test("a collection's parts come compact, in its order, with the caller state", function () {
    Http::fake(['*/collection/2344*' => Http::response(tmdbCollection())]);
    $user = apiUser(['read']);
    app(RateItem::class)->execute($user, MediaItem::factory()->movie()->create(['provider_ref' => '603']), 9);

    $collection = mcpTool('get_collection', ['provider' => 'tmdb', 'ref' => '2344'])->json('result.structuredContent.data');

    expect($collection['name'])->toBe('The Matrix Collection')
        ->and(array_column($collection['parts'], 'ref'))->toBe(['603', '604', '605'])
        ->and($collection['parts'][0]['state']['rating'])->toBe(9)
        ->and($collection)->not->toHaveKey('posterUrl');
});

test('a title comes in full with the caller state', function () {
    Http::fake(['*/movie/603*' => Http::response(jsonFixture('tmdb/movie')), ...providerDictionaryFakes()]);
    apiUser(['read']);

    $title = mcpTool('get_title', ['type' => 'movie', 'ref' => '603'])->json('result.structuredContent.data');

    expect($title['overview'])->not->toBeEmpty()
        ->and($title['genres'])->not->toBeEmpty()
        ->and($title['ids'])->toBe(['tmdb' => '603', 'imdb' => 'tt0133093', 'wikidata' => 'Q83495'])
        // One title in full keeps its own pictures, as addresses.
        ->and($title['posterUrl'])->toStartWith('https://')
        ->and($title['backdropUrl'])->toStartWith('https://')
        ->and($title)->not->toHaveKey('posterPath');
});

test('a title comes with the head of its credits on request, and its whole cast apart', function () {
    Http::fake(['*/movie/603*' => Http::response(jsonFixture('tmdb/movie')), ...providerDictionaryFakes()]);
    apiUser(['read']);

    $title = mcpTool('get_title', ['type' => 'movie', 'ref' => '603', 'with_credits' => true])->json('result.structuredContent.data');

    expect($title['credits']['cast'][0])->toBe(['provider' => 'tmdb', 'ref' => '6384', 'name' => 'Keanu Reeves', 'department' => 'acting', 'role' => 'Neo'])
        ->and(mcpTool('get_title', ['type' => 'movie', 'ref' => '603'])->json('result.structuredContent.data'))->not->toHaveKey('credits');

    mcpTool('get_cast', ['type' => 'movie', 'ref' => '603'])
        ->assertJsonCount(2, 'result.structuredContent.data.cast')
        ->assertJsonPath('result.structuredContent.data.crew.0.department', 'directing');
});

test('a title without a backdrop simply has none', function () {
    Http::fake(['*/movie/603*' => Http::response([...jsonFixture('tmdb/movie'), 'backdrop_path' => null]), ...providerDictionaryFakes()]);
    apiUser(['read']);

    $title = mcpTool('get_title', ['type' => 'movie', 'ref' => '603'])->json('result.structuredContent.data');

    expect($title['posterUrl'])->toStartWith('https://')
        ->and($title)->not->toHaveKey('backdropUrl');
});

test("a show's own pictures come with it, its seasons' cards go without", function () {
    Http::fake(['*/tv/1399*' => Http::response(jsonFixture('tmdb/tv')), ...providerDictionaryFakes()]);
    apiUser(['read']);

    $show = mcpTool('get_title', ['type' => 'show', 'ref' => '1399'])->json('result.structuredContent.data');

    expect($show['posterUrl'])->toStartWith('https://')
        ->and($show['children'][0])->not->toHaveKey('posterUrl');
});

test("a person's titles come compact, cut to a part, with the caller state", function () {
    Http::fake(['*/person/6384*' => Http::response(jsonFixture('tmdb/person'))]);
    $user = apiUser(['read']);
    app(RateItem::class)->execute($user, MediaItem::factory()->movie()->create(['provider_ref' => '603']), 9);

    $all = mcpTool('get_credits', ['kind' => 'person', 'provider' => 'tmdb', 'ref' => '6384'])->json('result.structuredContent');

    expect($all['data'])->toHaveCount(4)
        ->and($all['data'][1]['media'])->not->toHaveKey('posterUrl')
        ->and($all['data'][1]['media']['state']['rating'])->toBe(9)
        ->and($all['meta']['creator']['name'])->toBe('Keanu Reeves');

    mcpTool('get_credits', ['kind' => 'person', 'provider' => 'tmdb', 'ref' => '6384', 'department' => 'directing'])
        ->assertJsonCount(1, 'result.structuredContent.data')
        ->assertJsonPath('result.structuredContent.data.0.media.title', 'Man of Tai Chi');
});

test("a network's next page is asked for at the network's address", function () {
    Http::fake(['*/discover/tv*' => fakeDiscover(12)]);
    apiUser(['read']);

    mcpTool('get_credits', ['kind' => 'network', 'provider' => 'tmdb', 'ref' => '49', 'page' => 2])
        ->assertJsonPath('result.structuredContent.meta.hasMore', true)
        ->assertJsonPath('result.structuredContent.data.0.media.type', 'show')
        ->assertJsonPath('result.structuredContent.data.0.roles', ['network']);
});

test("a filter of the other kind of creator comes back as the api's reason", function () {
    apiUser(['read']);

    expect(mcpRefusal(mcpTool('get_credits', ['kind' => 'company', 'provider' => 'tmdb', 'ref' => '41077', 'department' => 'acting'])))
        ->toBe(__('validation.prohibited', ['attribute' => 'department']));

    Http::assertNothingSent();
});

test('the library comes a page at a time, without links to follow', function () {
    $user = apiUser(['read']);

    foreach (range(1, 3) as $index) {
        $movie = MediaItem::factory()->movie()->create(['title' => "Film {$index}"]);
        app(MarkWatched::class)->execute($user, $movie, WatchedAt::at(CarbonImmutable::parse("2026-0{$index}-01")));
    }

    $response = mcpTool('get_library', ['tab' => 'history', 'per_page' => 2, 'page' => 2])
        ->assertJsonPath('result.structuredContent.meta.total', 3)
        ->assertJsonPath('result.structuredContent.meta.currentPage', 2)
        ->assertJsonPath('result.structuredContent.data.0.title', 'Film 1')
        ->assertJsonPath('result.structuredContent.data.0.state.watched', true);

    expect($response->json('result.structuredContent'))->not->toHaveKey('links');
});

test('the history of shows names the shows watched in, not their episodes', function () {
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    app(MarkWatched::class)->execute($user, episodeOf($show, 1, 1), WatchedAt::now());
    app(MarkWatched::class)->execute($user, episodeOf($show, 1, 2), WatchedAt::now());

    mcpTool('get_library', ['tab' => 'history', 'type' => 'show'])
        ->assertJsonPath('result.structuredContent.meta.total', 1)
        ->assertJsonPath('result.structuredContent.data.0.type', 'show')
        ->assertJsonPath('result.structuredContent.data.0.ref', $show->provider_ref);
});

test("the user's tens come without paging through every rating", function () {
    $user = apiUser(['read']);
    app(RateItem::class)->execute($user, MediaItem::factory()->show()->create(['title' => 'Best']), RatingScale::MAX);
    app(RateItem::class)->execute($user, MediaItem::factory()->show()->create(['title' => 'Fine']), 7);

    mcpTool('get_library', ['tab' => 'ratings', 'type' => 'show', 'min_rating' => RatingScale::MAX])
        ->assertJsonPath('result.structuredContent.meta.total', 1)
        ->assertJsonPath('result.structuredContent.data.0.title', 'Best');
});

test('up next names the first unwatched episode of each show', function () {
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08', '2020-01-15']]);
    app(MarkWatched::class)->execute($user, episodeOf($show, 1, 1), WatchedAt::now());

    mcpTool('get_up_next')
        ->assertJsonPath('result.structuredContent.data.0.show.ref', $show->provider_ref)
        ->assertJsonPath('result.structuredContent.data.0.episode.number', 2)
        ->assertJsonPath('result.structuredContent.data.0.watchedEpisodes', 1)
        ->assertJsonPath('result.structuredContent.data.0.remainingEpisodes', 2);
});

test('an empty answer still says "none"', function () {
    apiUser(['read']);

    mcpTool('get_up_next')->assertJsonPath('result.structuredContent.data', []);
});

test("the calendar starts on the caller's today and spans a week by default", function () {
    // Noon in Greenwich is two in the morning of the next day on Kiritimati.
    Sanctum::actingAs(User::factory()->create(['preferences' => ['timezone' => 'Pacific/Kiritimati']]), ['read']);

    mcpTool('get_calendar')
        ->assertJsonPath('result.structuredContent.meta.from', '2026-10-11')
        ->assertJsonPath('result.structuredContent.meta.to', '2026-10-17');
});

test('the calendar answers each day as the api does, compact', function () {
    enableGamesModule();
    apiUser(['read']);
    CatalogEvent::factory()->create(['name' => 'Showcase', 'starts_at' => CarbonImmutable::parse('2026-10-14 18:00', 'UTC'), 'ends_at' => null]);

    $api = $this->getJson(route('api.v1.calendar', ['from' => '2026-10-10', 'to' => '2026-10-20']))->json();

    $event = mcpTool('get_calendar', ['from' => '2026-10-10', 'days' => 11])
        ->assertJsonPath('result.structuredContent.meta.to', $api['meta']['to'])
        ->assertJsonPath('result.structuredContent.data.0.date', $api['data'][0]['date'])
        ->json('result.structuredContent.data.0.events.0');

    expect($event['name'])->toBe('Showcase')
        // The same event, less its picture.
        ->and($api['data'][0]['events'][0])->toHaveKey('logoPath')
        ->and($event)->toHaveKeys(['provider', 'ref', 'name', 'startsAt'])
        ->and($event)->not->toHaveKey('logoPath');
});

test('the countdowns come soonest first, searched by name', function () {
    $user = apiUser(['read']);

    foreach (['Dune' => '2026-10-12', 'Far Away' => '2030-05-01'] as $title => $date) {
        $movie = MediaItem::factory()->movie()->create(['title' => $title, 'release_date' => $date]);
        $user->watchlist()->items()->create(['media_item_id' => $movie->id, 'position' => 1]);
    }

    mcpTool('get_countdowns')
        ->assertJsonPath('result.structuredContent.data.0.media.title', 'Dune')
        ->assertJsonPath('result.structuredContent.data.1.media.releaseDate', '2030-05-01')
        ->assertJsonPath('result.structuredContent.meta.types.0', ['type' => 'movie', 'count' => 2]);

    mcpTool('get_countdowns', ['query' => 'far', 'type' => 'movie'])
        ->assertJsonPath('result.structuredContent.meta.total', 1)
        ->assertJsonPath('result.structuredContent.data.0.media.title', 'Far Away');
});

test('statistics come for a year, and a section on its own', function () {
    $user = apiUser(['read']);
    $movie = MediaItem::factory()->movie()->create(['runtime' => 100]);
    Play::factory()->for($user)->for($movie, 'mediaItem')->create(['watched_at' => '2025-03-01 20:00:00']);
    projectLibrary($user);

    mcpTool('get_statistics', ['period' => '2025'])
        ->assertJsonPath('result.structuredContent.meta.period.from', '2025-01-01')
        ->assertJsonPath('result.structuredContent.data.summary.time.total', 100);

    mcpTool('get_statistics', ['period' => 'all', 'section' => 'taste'])
        ->assertJsonPath('result.structuredContent.data.top.0.amount', 100);

    expect(mcpRefusal(mcpTool('get_statistics', ['from' => '2025-01-01'])))->not->toBeEmpty();
});

test('trending titles come in their three sections, compact', function () {
    Http::fake([
        '*/trending/movie/week*' => Http::response(['results' => []]),
        '*/trending/tv/week*' => Http::response(['results' => [['id' => 1399, 'name' => 'Game of Thrones', 'poster_path' => '/g.jpg', 'first_air_date' => '2011-04-17']]]),
        '*/tv/popular*' => Http::response(['results' => []]),
        '*/tv/on_the_air*' => Http::response(['results' => []]),
        ...providerDictionaryFakes(),
    ]);
    apiUser(['read']);

    $response = mcpTool('get_trending', ['type' => 'show'])
        ->assertJsonPath('result.structuredContent.data.trending.0.title', 'Game of Thrones')
        ->assertJsonPath('result.structuredContent.meta.type', 'show');

    expect($response->json('result.structuredContent.data.trending.0'))->not->toHaveKey('posterPath')
        // An empty section is left out, like every empty field.
        ->and($response->json('result.structuredContent.data'))->not->toHaveKey('popular')
        ->and($response->json('result.structuredContent.meta'))->not->toHaveKey('failed');
});

test('the history lists each viewing with the id that deletes it', function () {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create();
    app(MarkWatched::class)->execute($user, $movie, WatchedAt::at(CarbonImmutable::parse('2026-01-01')));
    app(MarkWatched::class)->execute($user, $movie, WatchedAt::at(CarbonImmutable::parse('2026-02-01')));

    $plays = mcpTool('get_history', ['type' => 'movie', 'ref' => $movie->provider_ref])->json('result.structuredContent.data');

    expect($plays)->toHaveCount(2);

    mcpTool('delete_history_entry', ['play_id' => $plays[0]['id']])
        ->assertJsonPath('result.structuredContent.data.state.plays', 1);
});

test('an entry of the history is corrected by its id', function () {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create();
    app(MarkWatched::class)->execute($user, $movie, WatchedAt::at(CarbonImmutable::parse('2026-01-01')));
    $play = $user->plays()->sole();

    mcpTool('update_history_entry', ['play_id' => $play->id, 'watched_at' => '2025-06-01T20:00:00Z'])
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.data.watchedAt', '2025-06-01T20:00:00+00:00');

    expect($play->refresh()->watched_at?->toDateString())->toBe('2025-06-01');
    mcpRefusal(mcpTool('update_history_entry', ['play_id' => $play->id, 'watched_at' => '2031-01-01']));
    mcpRefusal(mcpTool('update_history_entry', ['play_id' => $play->id]));
});

test('the history by title names each title once', function () {
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    app(MarkWatched::class)->execute($user, episodeOf($show, 1, 1), WatchedAt::now());
    app(MarkWatched::class)->execute($user, episodeOf($show, 1, 2), WatchedAt::now());

    mcpTool('get_library', ['by' => HistoryGrouping::Title->value])
        ->assertJsonPath('result.structuredContent.meta.total', 1)
        ->assertJsonPath('result.structuredContent.data.0.ref', $show->provider_ref);
});

test('the history of a show names each episode watched under it', function () {
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    app(MarkWatched::class)->execute($user, episodeOf($show, 1, 1), WatchedAt::at(CarbonImmutable::parse('2026-01-01')));
    app(MarkWatched::class)->execute($user, episodeOf($show, 1, 2), WatchedAt::at(CarbonImmutable::parse('2026-02-01')));

    mcpTool('get_history', ['type' => 'show', 'ref' => $show->provider_ref, 'per_page' => 1])
        ->assertJsonPath('result.structuredContent.meta.total', 2)
        ->assertJsonPath('result.structuredContent.data.0.media.ref', episodeOf($show, 1, 2)->provider_ref);
});

test('suggestions list their kinds, and none here is none', function () {
    apiUser(['read']);

    mcpTool('get_suggestions')->assertJsonPath('result.structuredContent.data', []);
});

test('notifications are read and marked as read', function () {
    $user = apiUser();
    $user->notify(new MediaEvent(premiereEvent('The Matrix', '603')));

    mcpTool('get_notifications')->assertJsonPath('result.structuredContent.meta.total', 1);
    mcpTool('mark_notifications_read')->assertJsonPath('result.structuredContent.done', true);

    expect($user->unreadNotifications()->count())->toBe(0);
});

// Writing

test('marking a title watched writes a play from the api and answers with its new state', function () {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create();

    mcpTool('mark_watched', ['type' => 'movie', 'ref' => $movie->provider_ref])
        ->assertJsonPath('result.structuredContent.meta.created', 1)
        ->assertJsonPath('result.structuredContent.data.state.watched', true)
        // A film moves no state but its own, which the card carries: nothing left to repeat.
        ->assertJsonMissingPath('result.structuredContent.states');

    expect(Play::query()->where('user_id', $user->id)->sole()->source)->toBe(MutationSource::api()->value());
});

test("an episode marked watched answers its own state once and its season's and show's beside it", function () {
    apiUser();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $episode = episodeOf($show, 1, 1);

    $answer = mcpTool('mark_watched', ['type' => 'episode', 'ref' => $episode->provider_ref])
        ->assertJsonPath('result.structuredContent.data.state.watched', true)
        ->json('result.structuredContent.states');

    expect(array_keys($answer))->toEqualCanonicalizing(['season:'.seasonOf($show, 1)->provider_ref, "show:{$show->provider_ref}"]);
});

test('a play marked by an assistant is announced as coming from the api', function () {
    Event::fake([PlayRecorded::class]);
    apiUser();
    $movie = MediaItem::factory()->movie()->create();

    mcpTool('mark_watched', ['type' => 'movie', 'ref' => $movie->provider_ref]);

    Event::assertDispatched(PlayRecorded::class, fn (PlayRecorded $e): bool => $e->source->value() === MutationSource::api()->value());
});

test('a play can be dated, but not in the future: the api says why', function () {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create();

    expect(mcpRefusal(mcpTool('mark_watched', ['type' => 'movie', 'ref' => $movie->provider_ref, 'watched_at' => today()->addDay()->toDateString()])))
        ->toBe(__('app.pick_a_valid_date_no_later'));

    mcpTool('mark_watched', ['type' => 'movie', 'ref' => $movie->provider_ref, 'watched_at' => '2026-03-01T21:30']);

    expect(Play::query()->where('user_id', $user->id)->sole()->watched_at->toDateTimeString())->toBe('2026-03-01 21:30:00');
});

test('a time the assistant gives without a zone is the user\'s own clock', function () {
    $user = User::factory()->create(['preferences' => ['timezone' => 'Europe/Warsaw']]);
    Sanctum::actingAs($user, ['read', 'write']);
    $movie = MediaItem::factory()->movie()->create();

    mcpTool('mark_watched', ['type' => 'movie', 'ref' => $movie->provider_ref, 'watched_at' => '2026-03-01T21:30']);

    expect(Play::query()->where('user_id', $user->id)->sole()->watched_at?->getTimestamp())
        ->toBe(CarbonImmutable::parse('2026-03-01T20:30:00Z')->getTimestamp());
});

test('the next episode of a show is marked alone', function () {
    $user = apiUser();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);

    mcpTool('mark_watched', ['type' => 'show', 'ref' => $show->provider_ref, 'next_episode' => true])
        ->assertJsonPath('result.structuredContent.data.type', 'episode')
        ->assertJsonPath('result.structuredContent.data.number', 1);

    expect(Play::query()->where('user_id', $user->id)->sole()->media_item_id)->toBe(episodeOf($show, 1, 1)->id);
});

test('an episode can be marked with every one before it', function () {
    $user = apiUser();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08', '2020-01-15']]);

    mcpTool('mark_watched', ['type' => 'episode', 'ref' => episodeOf($show, 1, 3)->provider_ref, 'mark_earlier' => true])
        ->assertJsonPath('result.structuredContent.meta.created', 3);

    expect(Play::query()->where('user_id', $user->id)->count())->toBe(3);
});

test('unmarking takes the viewing back', function () {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create();
    app(MarkWatched::class)->execute($user, $movie, WatchedAt::now());

    mcpTool('unmark_watched', ['type' => 'movie', 'ref' => $movie->provider_ref])
        ->assertJsonPath('result.structuredContent.meta.deleted', 1);

    expect(Play::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

test('a ref nobody serves comes back as a sentence, not a failure', function () {
    Http::fake(['*/movie/999999*' => Http::response(['status_code' => 34], 404), ...providerDictionaryFakes()]);
    $user = apiUser();

    expect(mcpRefusal(mcpTool('mark_watched', ['type' => 'movie', 'ref' => '999999'])))->toBe(__('mcp.nothing_at_this_address'));
    expect(Play::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

test('a type the instance does not serve is refused before anything is asked', function () {
    apiUser();

    mcpRefusal(mcpTool('mark_watched', ['type' => 'podcast', 'ref' => '1']));

    Http::assertNothingSent();
});

test('a rating replaces the earlier one, and is taken away on its own', function () {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create();
    app(RateItem::class)->execute($user, $movie, 4);

    mcpTool('rate', ['type' => 'movie', 'ref' => $movie->provider_ref, 'rating' => 9])
        ->assertJsonPath('result.structuredContent.data.state.rating', 9);

    mcpTool('remove_rating', ['type' => 'movie', 'ref' => $movie->provider_ref]);

    expect(Rating::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

test('taking a rating off a title nobody stored says there is nothing to take off', function () {
    Http::fake();
    apiUser();

    expect(mcpRefusal(mcpTool('remove_rating', ['type' => 'movie', 'ref' => '603'])))->toBe(__('media.this_title_has_nothing_to_take_off'));
    Http::assertNothingSent();
});

test('a rating off the scale is refused', function () {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create();

    mcpRefusal(mcpTool('rate', ['type' => 'movie', 'ref' => $movie->provider_ref, 'rating' => RatingScale::MAX + 1]));

    expect(Rating::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

test('a title is put on hold and taken off it', function () {
    apiUser();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);

    mcpTool('set_status', ['type' => 'show', 'ref' => $show->provider_ref, 'status' => 'on_hold'])
        ->assertJsonPath('result.structuredContent.data.state.status', 'on_hold');

    $state = mcpTool('set_status', ['type' => 'show', 'ref' => $show->provider_ref, 'status' => 'none'])
        ->json('result.structuredContent.data.state');

    expect($state)->not->toHaveKey('status');
});

test('a favorite and a bell are set on a title', function () {
    apiUser();
    $movie = MediaItem::factory()->movie()->create();

    mcpTool('set_favorite', ['type' => 'movie', 'ref' => $movie->provider_ref, 'favorite' => true])
        ->assertJsonPath('result.structuredContent.data.state.favorite', true);

    mcpTool('follow_releases', ['type' => 'movie', 'ref' => $movie->provider_ref, 'mode' => 'follow'])
        ->assertJsonPath('result.structuredContent.data.state.follow', 'follow');
});

test('a creator is addressed where the api keeps its bell', function () {
    apiUser();

    // Only a collection can be muted: the api's rule, reached at the person's address.
    expect(mcpRefusal(mcpTool('follow_creator', ['kind' => 'person', 'provider' => 'tmdb', 'ref' => '6384', 'mode' => 'mute'])))
        ->toBe(__('validation.in', ['attribute' => 'mode']));

    Http::assertNothingSent();
});

test('a finished show is started again and the rewatch cancelled', function () {
    $user = apiUser();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    app(MarkWatched::class)->execute($user, $show, WatchedAt::now());

    mcpTool('start_rewatch', ['type' => 'show', 'ref' => $show->provider_ref])
        ->assertJsonPath('result.structuredContent.data.state.cycle', 2);

    // Back in the first cycle, which goes without saying.
    expect(mcpTool('cancel_rewatch', ['type' => 'show', 'ref' => $show->provider_ref])->json('result.structuredContent.data.state'))
        ->not->toHaveKey('cycle');
    expect(mcpRefusal(mcpTool('cancel_rewatch', ['type' => 'show', 'ref' => $show->provider_ref])))
        ->toBe(__('media.there_is_no_rewatch_to_undo'));
});

test('cancel_rewatch given the cycle it saw cancels that one and no other', function () {
    $user = apiUser();
    $show = makeShowTree([1 => ['2020-01-01']]);
    app(MarkWatched::class)->execute($user, $show, WatchedAt::now());
    app(StartRewatch::class)->execute($user, $show);
    app(MarkWatched::class)->execute($user, $show, WatchedAt::now());
    app(StartRewatch::class)->execute($user, $show);

    mcpTool('cancel_rewatch', ['type' => 'show', 'ref' => $show->provider_ref, 'cycle' => 3])
        ->assertJsonPath('result.structuredContent.data.state.cycle', 2);

    expect(mcpRefusal(mcpTool('cancel_rewatch', ['type' => 'show', 'ref' => $show->provider_ref, 'cycle' => 3])))
        ->toBe(__('media.history_changed_reload'))
        ->and(WatchCycle::query()->where('media_item_id', $show->id)->count())->toBe(1);
});

test('start_over starts a dropped game over and answers its state', function () {
    enableGamesModule();
    $user = apiUser();
    $game = MediaItem::factory()->game()->create();
    app(DropAttempt::class)->execute($user, $game, WatchedAt::now(), 120);

    mcpTool('start_over', ['type' => 'game', 'ref' => $game->provider_ref])
        ->assertJsonPath('result.structuredContent.data.state.status', 'in_progress')
        ->assertJsonPath('result.structuredContent.data.state.progress', 0);
});

// Lists

test('a list is made, filled, emptied, renamed and deleted', function () {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create();

    $id = mcpTool('create_list', ['title' => 'Light films'])->json('result.structuredContent.data.id');

    mcpTool('add_to_list', ['items' => [['type' => 'movie', 'ref' => $movie->provider_ref]], 'list_id' => $id])
        ->assertJsonPath('result.structuredContent.data.0.outcome', ListAddOutcome::Added->value)
        ->assertJsonPath("result.structuredContent.states.movie:{$movie->provider_ref}.listIds", [$id]);
    mcpTool('get_list', ['list_id' => $id])
        ->assertJsonPath('result.structuredContent.data.items.0.media.ref', $movie->provider_ref);

    mcpTool('remove_from_list', ['type' => 'movie', 'ref' => $movie->provider_ref, 'list_id' => $id]);
    expect(MediaList::query()->findOrFail($id)->items()->count())->toBe(0);

    // What the assistant left out stays as it was.
    $visibility = MediaList::query()->findOrFail($id)->is_public;

    mcpTool('update_list', ['list_id' => $id, 'title' => 'Light ones'])
        ->assertJsonPath('result.structuredContent.data.title', 'Light ones');

    expect(MediaList::query()->findOrFail($id)->is_public)->toBe($visibility);

    mcpTool('delete_list', ['list_id' => $id]);
    expect(MediaList::query()->whereKey($id)->exists())->toBeFalse();
});

test('describing a list is one update that leaves its title and visibility as they were', function () {
    $user = apiUser();
    $list = app(CreateList::class)->execute($user, 'Sundays', isPublic: false);
    $routes = [];
    Event::listen(RequestHandled::class, function (RequestHandled $handled) use (&$routes): void {
        $routes[] = $handled->request->route()?->getName();
    });

    mcpTool('update_list', ['list_id' => $list->id, 'description' => 'With mum'])
        ->assertJsonPath('result.structuredContent.data.description', 'With mum');

    expect($list->refresh())->title->toBe('Sundays')->is_public->toBeFalse()
        ->and(array_values(array_filter($routes, fn (?string $name): bool => $name !== 'api.mcp')))->toBe(['api.v1.lists.update']);
});

test('adding to a list keeps the title on its other lists', function () {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create();
    $first = app(CreateList::class)->execute($user, 'First');
    $second = app(CreateList::class)->execute($user, 'Second');
    app(AddToList::class)->execute($user, $first, ListTarget::item($movie->id));

    mcpTool('add_to_list', ['items' => [['type' => 'movie', 'ref' => $movie->provider_ref]], 'list_id' => $second->id]);

    expect($movie->listItems()->pluck('list_id')->sort()->values()->all())->toBe([$first->id, $second->id]);
});

test('many titles go on a list in one call, in the order given, each saying how it went', function () {
    $user = apiUser();
    $list = app(CreateList::class)->execute($user, 'Marvel');
    [$there, $first, $second] = MediaItem::factory()->movie()->count(3)->create()->all();
    app(AddToList::class)->execute($user, $list, ListTarget::item($there->id));

    mcpTool('add_to_list', ['list_id' => $list->id, 'items' => [
        ['type' => 'movie', 'ref' => $second->provider_ref],
        ['type' => 'movie', 'ref' => $there->provider_ref],
        ['type' => 'movie', 'ref' => $first->provider_ref],
    ]])
        ->assertJsonPath('result.structuredContent.data.0.outcome', ListAddOutcome::Added->value)
        ->assertJsonPath('result.structuredContent.data.1.outcome', ListAddOutcome::Present->value)
        ->assertJsonPath('result.structuredContent.meta.itemsCount', 3);

    expect($list->items()->orderBy('position')->pluck('media_item_id')->all())->toBe([$there->id, $second->id, $first->id]);
});

test("a list that is not the user's is refused by the library, as a sentence", function () {
    apiUser();
    $movie = MediaItem::factory()->movie()->create();
    $theirs = app(CreateList::class)->execute(User::factory()->create(), 'Theirs', isPublic: false);

    expect(mcpRefusal(mcpTool('add_to_list', ['list_id' => $theirs->id, 'items' => [['type' => 'movie', 'ref' => $movie->provider_ref]]])))
        ->toBe(__('mcp.nothing_at_this_address'))
        ->and($theirs->items()->count())->toBe(0);
});

test("a list's items are put in a new order by the ids get_list gives", function () {
    $user = apiUser();
    $list = app(CreateList::class)->execute($user, 'Marvel');

    foreach (MediaItem::factory()->movie()->count(3)->create() as $movie) {
        app(AddToList::class)->execute($user, $list, ListTarget::item($movie->id));
    }

    [$first, $second, $third] = mcpTool('get_list', ['list_id' => $list->id])->json('result.structuredContent.data.items.*.id');

    // The one left out keeps its place after those given.
    mcpTool('reorder_list_items', ['list_id' => $list->id, 'item_ids' => [$third, $first]])
        ->assertJsonPath('result.isError', false);

    expect($list->items()->pluck('id')->all())->toBe([$third, $first, $second]);
});

test('a list read by an assistant names what the user did with each title', function () {
    $user = apiUser(['read']);
    $movie = MediaItem::factory()->movie()->create();
    $list = app(CreateList::class)->execute($user, 'Marvel');
    app(AddToList::class)->execute($user, $list, ListTarget::item($movie->id));
    app(RateItem::class)->execute($user, $movie, 8);

    mcpTool('get_list', ['list_id' => $list->id])
        ->assertJsonPath('result.structuredContent.data.items.0.media.state.rating', 8);
});

test('a list is read a page at a time, and one item moves without the rest of it', function () {
    $user = apiUser();
    $list = app(CreateList::class)->execute($user, 'Marvel');

    foreach (range(1, 3) as $ignored) {
        app(AddToList::class)->execute($user, $list, ListTarget::item(MediaItem::factory()->movie()->create()->id));
    }

    $page = mcpTool('get_list', ['list_id' => $list->id, 'per_page' => 2, 'page' => 2]);

    expect($page->json('result.structuredContent.data.items'))->toHaveCount(1)
        ->and($page->json('result.structuredContent.meta.lastPage'))->toBe(2);

    $last = $page->json('result.structuredContent.data.items.0.id');

    mcpTool('move_list_item', ['list_id' => $list->id, 'item_id' => $last, 'position' => 1])->assertJsonPath('result.isError', false);

    expect($list->items()->pluck('id')->first())->toBe($last);
});

test("the user's lists are put in a new order, the Backlog first whatever is given", function () {
    $user = apiUser();
    $first = app(CreateList::class)->execute($user, 'First');
    $second = app(CreateList::class)->execute($user, 'Second');

    mcpTool('reorder_lists', ['list_ids' => [$second->id, $first->id, $user->watchlist()->id]])->assertJsonPath('result.isError', false);

    expect(mcpTool('get_lists')->json('result.structuredContent.data.*.id'))->toBe([$user->watchlist()->id, $second->id, $first->id]);
});

test('a list is copied with what is on it, and the copy is a list of its own', function () {
    $user = apiUser();
    $list = app(CreateList::class)->execute($user, 'Marvel');
    $movie = MediaItem::factory()->movie()->create();
    app(AddToList::class)->execute($user, $list, ListTarget::item($movie->id));

    $copy = mcpTool('duplicate_list', ['list_id' => $list->id])->json('result.structuredContent.data.id');

    expect($copy)->not->toBe($list->id)
        ->and(MediaList::query()->findOrFail($copy)->items()->pluck('media_item_id')->all())->toBe([$movie->id]);
});

test("someone else's private list is neither reordered nor copied by the assistant, a public one may be copied", function () {
    $user = apiUser();
    $owner = User::factory()->create();
    $private = app(CreateList::class)->execute($owner, 'Private', isPublic: false);
    $public = app(CreateList::class)->execute($owner, 'Public', isPublic: true);

    expect(mcpRefusal(mcpTool('reorder_list_items', ['list_id' => $private->id, 'item_ids' => [1]])))->toBe(__('mcp.nothing_at_this_address'))
        ->and(mcpRefusal(mcpTool('duplicate_list', ['list_id' => $private->id])))->toBe(__('mcp.nothing_at_this_address'))
        ->and(mcpRefusal(mcpTool('reorder_list_items', ['list_id' => $public->id, 'item_ids' => [1]])))->toBe(__('mcp.nothing_at_this_address'));

    $copy = mcpTool('duplicate_list', ['list_id' => $public->id])->json('result.structuredContent.data.id');

    expect(MediaList::query()->findOrFail($copy)->user_id)->toBe($user->id);
});

test("someone else's history entry is not the assistant's to delete", function () {
    apiUser();
    $theirs = Play::factory()->create();
    projectEveryLibrary();

    mcpRefusal(mcpTool('delete_history_entry', ['play_id' => $theirs->id]));

    expect(Play::query()->whereKey($theirs->id)->exists())->toBeTrue();
});

test("someone else's list is not there", function () {
    apiUser();
    $list = app(CreateList::class)->execute(User::factory()->create(), 'Theirs', isPublic: false);

    expect(mcpRefusal(mcpTool('get_list', ['list_id' => $list->id])))->toBe(__('mcp.nothing_at_this_address'));
});

test('progress is logged in the type\'s own unit', function () {
    enableBooksModule();
    fakeHardcover(['Details' => 'book']);
    apiUser();

    mcpTool('log_progress', ['type' => 'book', 'ref' => '2459845', 'add' => 40])
        ->assertJsonPath('result.structuredContent.data.state.progress', 40);
});
