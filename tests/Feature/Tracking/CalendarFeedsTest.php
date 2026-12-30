<?php

use App\Actions\Library\SyncListMembership;
use App\Catalog\EpisodeBadge;
use App\Catalog\Providers\Igdb\IgdbReleases;
use App\Models\CatalogEvent;
use App\Models\MediaItem;
use App\Models\User;
use App\Tracking\Surfaces\FeedFilter;
use App\Tracking\Surfaces\FeedScope;
use App\Tracking\Surfaces\IcsFeed;
use App\Tracking\Surfaces\RssFeed;

/**
 * One release of every kind a feed carries, each title on the user's watchlist.
 *
 * @return array{int, int, int, int}
 */
function feedLibrary(User $user): array
{
    $film = MediaItem::factory()->movie()->create(['provider_ref' => '603', 'title' => 'Bravo Film', 'release_date' => today()->addDays(5)->toDateString()]);
    $game = MediaItem::factory()->game()->create([
        'provider_ref' => '1942',
        'title' => 'Charlie Game',
        'release_date' => '2020-01-01',
        'metadata' => ['platformReleases' => [
            ['date' => today()->addDays(7)->toDateString(), 'platform' => 'PC', 'status' => null, 'region' => 'worldwide'],
            ['date' => today()->addDays(9)->toDateString(), 'platform' => 'PS5', 'status' => 'Early Access', 'region' => 'worldwide'],
        ]],
    ]);
    $show = MediaItem::factory()->show()->create(['provider_ref' => '1399', 'title' => 'Alpha Show']);
    $season = MediaItem::factory()->season($show, 2)->create();
    $opening = MediaItem::factory()->episode($season, 1, today()->addDays(3)->toDateString())->create(['title' => 'Opening', 'metadata' => ['episodeBadge' => EpisodeBadge::SeasonPremiere->value]]);
    $middle = MediaItem::factory()->episode($season, 2, today()->addDays(10)->toDateString())->create(['title' => 'Middle']);
    $middle->update(['release_time' => today()->addDays(10)->setTime(1, 0)]);
    CatalogEvent::factory()->create(['ref' => '6045', 'name' => 'Delta Showcase', 'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHours(2)]);

    foreach ([$film, $game, $show] as $title) {
        app(SyncListMembership::class)->execute($user, $title, [$user->watchlist()->id]);
    }

    return [$opening->id, $middle->id, $film->id, $game->id];
}

/** @return list<string> */
function uidsOf(string $ics): array
{
    $uids = array_keys(icalEvents($ics));
    sort($uids);

    return $uids;
}

test('calendar and RSS identifiers follow an episode through renumbering and exclude withdrawn parts', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => [today()->addDays(3)->toDateString()]]);
    $episode = episodeOf($show, 1, 1);
    app(SyncListMembership::class)->execute($user, $show, [$user->watchlist()->id]);
    $ids = function (FeedFilter $filter = new FeedFilter) use ($user): array {
        $ics = uidsOf(app(IcsFeed::class)->render($user, $filter));
        $rss = rssItems(app(RssFeed::class)->render($user, $filter));

        return [$ics, array_map(fn (SimpleXMLElement $item): string => (string) $item->guid, $rss)];
    };
    [$calendar, $reader] = $ids();
    expect($calendar)->toHaveCount(1)->toBe($reader);
    $episode->update(['number' => 3, 'provider_ref' => $show->provider_ref.':1:3']);
    expect($ids())->toBe([$calendar, $reader])
        ->and($ids(new FeedFilter(['show'])))->toBe([$calendar, $reader]);
    $episode->update(['gone_at' => now(), 'provider_ref' => 'archived-'.$episode->id]);
    expect($ids())->toBe([[], []]);
});

test('a game premiere keeps its feed ids across platform order changes only', function () {
    enableGamesModule();
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create(['release_date' => '2020-01-01']);
    app(SyncListMembership::class)->execute($user, $game, [$user->watchlist()->id]);

    $ids = function (array $platforms, ?string $status = null, int $days = 5, FeedFilter $filter = new FeedFilter) use ($game, $user): array {
        $rows = array_map(fn (string $platform): array => [
            'date' => today('UTC')->addDays($days)->timestamp,
            'platform' => ['abbreviation' => $platform],
            'release_region' => 8,
            'status' => ['name' => $status],
        ], $platforms);
        $game->update(['metadata' => ['platformReleases' => app(IgdbReleases::class)->byPlatform(['release_dates' => $rows])]]);
        $ics = app(IcsFeed::class)->render($user, $filter);
        $uids = uidsOf($ics);
        $rss = rssItems(app(RssFeed::class)->render($user, $filter));
        $label = implode(', ', $platforms);
        expect($uids)->toHaveCount(1)->and($rss)->toHaveCount(1)
            ->and((string) $rss[0]->guid)->toBe($uids[0])
            ->and((string) $rss[0]->description)->toContain($label)
            ->and($ics)->toContain('DESCRIPTION:'.str_replace(',', '\\,', $label));

        return $uids;
    };
    $before = $ids(['PC', 'PS5']);
    expect($ids(['PS5', 'PC']))->toBe($before)
        ->and($ids(['PS5', 'PC'], filter: new FeedFilter(['game'], FeedScope::Premieres)))->toBe($before)
        ->and($ids(['PC, PS5']))->not->toBe($before)
        ->and($ids(['PC']))->not->toBe($before)
        ->and($ids(['PC', 'PS5'], 'Early Access'))->not->toBe($before)
        ->and($ids(['PC', 'PS5'], days: 7))->not->toBe($before);
});

test('every release has a distinct calendar identifier', function () {
    enableGamesModule();
    $user = User::factory()->create();
    [$opening, $middle, $film, $game] = feedLibrary($user);

    $uids = uidsOf(app(IcsFeed::class)->render($user, new FeedFilter));

    expect($uids)->toEqualCanonicalizing([
        "episode-item{$opening}--".today()->addDays(3)->toDateString().'@videtrack',
        "episode-item{$middle}--".today()->addDays(10)->toDateString().'@videtrack',
        'event-igdb-6045@videtrack',
        "game-item{$game}-".md5('[["PC"],null]').'-'.today()->addDays(7)->toDateString().'@videtrack',
        "game-item{$game}-".md5('[["PS5"],"Early Access"]').'-'.today()->addDays(9)->toDateString().'@videtrack',
        "movie-item{$film}--".today()->addDays(5)->toDateString().'@videtrack',
    ]);
});

test('the feed leaves out a kind of title whose own sources keep it off the calendar', function () {
    enableGamesModule();
    $user = User::factory()->create(['preferences' => ['type_sources' => ['game' => ['calendar' => [], 'countdowns' => ['backlog']]]]]);
    [$opening, $middle, $film] = feedLibrary($user);

    expect(uidsOf(app(IcsFeed::class)->render($user, new FeedFilter)))->toEqualCanonicalizing([
        "episode-item{$opening}--".today()->addDays(3)->toDateString().'@videtrack',
        "episode-item{$middle}--".today()->addDays(10)->toDateString().'@videtrack',
        'event-igdb-6045@videtrack',
        "movie-item{$film}--".today()->addDays(5)->toDateString().'@videtrack',
    ]);
});

/** @return list<string> the SUMMARY of every event, unfolded */
function summariesOf(string $ics): array
{
    preg_match_all('/^SUMMARY:(.+)$/m', str_replace(["\r\n ", "\r\n"], ['', "\n"], $ics), $matches);

    return $matches[1];
}

test('the address narrows the feed to its types and to premieres, each release keeping its UID', function () {
    enableGamesModule();
    $user = User::factory()->create();
    feedLibrary($user);
    $token = $user->calendarToken();
    $everything = uidsOf($this->get(route('calendar.feed', ['token' => $token]))->getContent());

    $films = $this->get(route('calendar.feed', ['token' => $token, 'types' => 'movie']))->assertOk()->getContent();
    $premieres = $this->get(route('calendar.feed', ['token' => $token, 'scope' => 'premieres']))->assertOk()->getContent();
    $shows = $this->get(route('calendar.feed', ['token' => $token, 'types' => 'game,show', 'scope' => 'premieres']))->assertOk()->getContent();

    expect(summariesOf($films))->toBe(['Bravo Film'])
        ->and(summariesOf($premieres))->toEqualCanonicalizing(['Alpha Show S02E01 – Opening', 'Bravo Film', 'Charlie Game', 'Charlie Game'])
        ->and(summariesOf($shows))->toEqualCanonicalizing(['Alpha Show S02E01 – Opening', 'Charlie Game', 'Charlie Game'])
        ->and(array_diff(uidsOf($premieres), $everything))->toBe([]);
});

test('a variant the feed does not understand falls back instead of failing', function (array $query) {
    enableGamesModule();
    $user = User::factory()->create();
    feedLibrary($user);

    $body = $this->get(route('calendar.feed', ['token' => $user->calendarToken(), ...$query]))->assertOk()->getContent();

    expect(uidsOf($body))->toHaveCount(6);
})->with([
    'an unknown type' => [['types' => 'vinyl']],
    'a part of a title' => [['types' => 'episode']],
    'an unknown scope' => [['scope' => 'finales']],
    'a list instead of a string' => [['types' => ['movie'], 'scope' => ['premieres']]],
]);

test('a release tells what it is and links to its page, in the language of the account', function () {
    enableGamesModule();
    $user = User::factory()->create(['locale' => 'pl']);
    feedLibrary($user);
    app()->setLocale('en');

    $ics = str_replace("\r\n ", '', app(IcsFeed::class)->render($user, new FeedFilter));

    expect($ics)->toContain('DESCRIPTION:'.__('common.season_premiere', [], 'pl'))
        ->toContain('DESCRIPTION:PS5\nEarly Access')
        ->toContain('URL:'.url(route('episode.details', ['ref' => '1399', 'number' => 2, 'episode' => 1], absolute: false)))
        ->toContain('URL:'.url(route('movie.details', ['ref' => '603'], absolute: false)))
        ->and(app()->getLocale())->toBe('en');
});

test('each variant and language is kept apart in the cache', function () {
    enableGamesModule();
    $user = User::factory()->create();
    feedLibrary($user);
    $token = $user->calendarToken();

    $this->get(route('calendar.feed', ['token' => $token, 'types' => 'movie']))->assertOk();
    expect(uidsOf($this->get(route('calendar.feed', ['token' => $token]))->getContent()))->toHaveCount(6);

    $user->update(['locale' => 'pl']);
    expect($this->get(route('calendar.feed', ['token' => $token]))->getContent())->toContain(__('common.season_premiere', [], 'pl'));
});

test('a source switched off on the tracking page leaves the feeds at once, not when the cache runs out', function () {
    enableGamesModule();
    $user = User::factory()->create();
    feedLibrary($user);
    $token = $user->calendarToken();

    expect(uidsOf($this->get(route('calendar.feed', ['token' => $token]))->getContent()))->toHaveCount(6)
        ->and(rssItems($this->get(route('calendar.rss', ['token' => $token]))->getContent()))->not->toBeEmpty();

    // Every title is on the backlog: switching that row off empties both feeds of releases.
    $this->actingAs($user)->patch(route('settings.preferences.update'), ['calendar_watchlist' => false, 'calendar_events' => false])->assertSessionHasNoErrors();

    expect(uidsOf($this->get(route('calendar.feed', ['token' => $token]))->getContent()))->toBe([])
        ->and(rssItems($this->get(route('calendar.rss', ['token' => $token]))->getContent()))->toBe([]);
});

test('the RSS channel names its language as a tag a reader understands', function () {
    $user = User::factory()->create(['locale' => 'pt_BR']);

    $channel = simplexml_load_string((string) $this->get(route('calendar.rss', ['token' => $user->calendarToken()]))->getContent());

    expect((string) $channel?->channel->language)->toBe('pt-BR');
});

test("a blocked account's feeds are not there", function () {
    $user = User::factory()->blocked()->create();

    $this->get(route('calendar.feed', ['token' => $user->calendarToken()]))->assertNotFound();
    $this->get(route('calendar.rss', ['token' => $user->calendarToken()]))->assertNotFound();
});

test('the RSS channel carries the premieres as dated items under the iCal UIDs, newest first', function () {
    enableGamesModule();
    $user = User::factory()->create();
    feedLibrary($user);
    $token = $user->calendarToken();

    $response = $this->get(route('calendar.rss', ['token' => $token]))->assertOk();
    $everything = uidsOf($this->get(route('calendar.feed', ['token' => $token]))->getContent());

    expect($response->headers->get('Content-Type'))->toContain('application/rss+xml');

    $items = rssItems($response->getContent());
    $date = today()->addDays(3)->locale('en')->isoFormat('LL');

    expect(array_map(fn (SimpleXMLElement $item): string => (string) $item->title, $items))->toBe([
        'Charlie Game ('.today()->addDays(9)->locale('en')->isoFormat('LL').')',
        'Charlie Game ('.today()->addDays(7)->locale('en')->isoFormat('LL').')',
        'Bravo Film ('.today()->addDays(5)->locale('en')->isoFormat('LL').')',
        "Alpha Show S02E01 – Opening ({$date})",
    ])
        ->and(array_diff(array_map(fn (SimpleXMLElement $item): string => (string) $item->guid, $items), $everything))->toBe([])
        ->and((string) $items[3]->link)->toBe(url(route('episode.details', ['ref' => '1399', 'number' => 2, 'episode' => 1], absolute: false)))
        ->and((string) $items[3]->description)->toContain('<p>Season premiere</p>')
        ->and((string) $items[3]->pubDate)->toBe(today()->addDays(3)->toRfc2822String());
});

test('the RSS channel keeps to its window, every release when asked', function () {
    $user = User::factory()->create();
    $offsets = [-(RssFeed::PAST_DAYS + 1), -(RssFeed::PAST_DAYS - 1), RssFeed::FUTURE_DAYS - 1, RssFeed::FUTURE_DAYS + 1];

    foreach ($offsets as $offset) {
        $film = MediaItem::factory()->movie()->create(['title' => "Film {$offset}", 'release_date' => today()->addDays($offset)->toDateString()]);
        app(SyncListMembership::class)->execute($user, $film, [$user->watchlist()->id]);
    }

    $items = rssItems($this->get(route('calendar.rss', ['token' => $user->calendarToken(), 'scope' => 'all']))->assertOk()->getContent());

    expect(array_map(fn (SimpleXMLElement $item): string => explode(' (', (string) $item->title)[0], $items))
        ->toBe(['Film '.$offsets[2], 'Film '.$offsets[1]]);
});

test('the RSS channel speaks the language of the account', function () {
    enableGamesModule();
    $user = User::factory()->create(['locale' => 'pl']);
    feedLibrary($user);

    $xml = $this->get(route('calendar.rss', ['token' => $user->calendarToken()]))->getContent();
    $channel = simplexml_load_string($xml)->channel;
    $episode = rssItems($xml)[3];

    expect((string) $channel->language)->toBe('pl')
        ->and((string) $channel->description)->toBe(__('common.upcoming_releases_from_the_titles_you', [], 'pl'))
        ->and((string) $episode->title)->toBe('Alpha Show S02E01 – Opening ('.today()->addDays(3)->locale('pl')->isoFormat('LL').')')
        ->and((string) $episode->description)->toContain(__('common.season_premiere', [], 'pl'));
});

test('the RSS channel stops at its newest items', function () {
    $user = User::factory()->create();
    $show = MediaItem::factory()->show()->create(['title' => 'Long Show']);
    $season = MediaItem::factory()->season($show, 1)->create();

    foreach (range(1, RssFeed::MAX_ITEMS + 5) as $number) {
        MediaItem::factory()->episode($season, $number, today()->addDays(intdiv($number, 10))->toDateString())->create();
    }

    app(SyncListMembership::class)->execute($user, $show, [$user->watchlist()->id]);

    $items = rssItems($this->get(route('calendar.rss', ['token' => $user->calendarToken(), 'scope' => 'all']))->getContent());

    $titles = array_map(fn (SimpleXMLElement $item): string => (string) $item->title, $items);

    expect($items)->toHaveCount(RssFeed::MAX_ITEMS)
        ->and(implode("\n", $titles))->toContain('S01E'.(RssFeed::MAX_ITEMS + 5).' ')
        ->not->toContain('S01E01 ');
});

test('the RSS channel 404s on an unknown token', function () {
    $this->get(route('calendar.rss', ['token' => 'deadbeef']))->assertNotFound();
});
