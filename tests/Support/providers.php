<?php

use App\Catalog\Providers\Concerns\ThrottlesRequests;
use App\Catalog\Providers\Tmdb\TmdbProvider;
use App\Catalog\TitleStore;
use App\Models\MediaItem;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/** @param  array<int, array<string, mixed>>  $seasons */
function changingShow(array &$seasons): MediaItem
{
    Http::fake(providerDictionaryFakes());
    Http::fake(function (Request $request) use (&$seasons) {
        if (preg_match('#/tv/1399/season/(\d+)#', $request->url(), $match)) {
            return Http::response($seasons[(int) $match[1]]);
        }

        $show = jsonFixture('tmdb/tv');
        $show['seasons'] = array_values($seasons);

        return tmdbShowAnswer($show, $seasons)($request);
    });

    return app(TitleStore::class)->persist('show', '1399', 'en');
}

function tmdbProvider(): TmdbProvider
{
    return app(TmdbProvider::class);
}

/**
 * A client of a rate-limited service, asking as the provider clients do.
 */
function rateLimitedClient(): object
{
    return new class
    {
        use ThrottlesRequests;

        public function ask(string $limiter, int $perWindow, int $windowSeconds, float $maxWaitSeconds = self::RATE_WINDOW_MAX_WAIT_SECONDS): void
        {
            $this->throttle('A Service', $limiter, $perWindow, $windowSeconds, $maxWaitSeconds);
        }
    };
}

/**
 * $requests requests to a service booked now, through the limiter every
 * client shares; past a window's worth they are booked ahead. The clock
 * stands still from here on, or each wait would open the window it books.
 */
function bookRateWindow(string $limiter, int $perWindow, int $windowSeconds, int $requests): void
{
    Sleep::fake();
    $client = rateLimitedClient();

    foreach (range(1, $requests) as $ignored) {
        $client->ask($limiter, $perWindow, $windowSeconds, 1e9);
    }
}

/**
 * A Polish film as TMDB serves it: the Polish row filed, the English one
 * translated, posters in both languages and one without, the top logo Polish.
 *
 * @return array<string, mixed>
 */
function tmdbPolishFilm(): array
{
    $data = jsonFixture('tmdb/movie');
    $data['id'] = 31407;
    $data['title'] = 'Miś';
    $data['original_title'] = 'Miś';
    $data['original_language'] = 'pl';
    $data['poster_path'] = '/pl-poster.jpg';
    $data['translations'] = ['translations' => [
        ['iso_639_1' => 'en', 'iso_3166_1' => 'US', 'data' => ['title' => 'Teddy Bear']],
        ['iso_639_1' => 'pl', 'iso_3166_1' => 'PL', 'data' => ['title' => 'Miś']],
    ]];
    $data['images'] = [
        'posters' => [
            ['iso_639_1' => 'pl', 'file_path' => '/pl-poster.jpg'],
            ['iso_639_1' => 'pl', 'file_path' => '/pl-poster-2.jpg'],
            ['iso_639_1' => 'en', 'file_path' => '/en-poster.jpg'],
            ['iso_639_1' => null, 'file_path' => '/textless.jpg'],
        ],
        'backdrops' => [['iso_639_1' => null, 'file_path' => '/backdrop.jpg']],
        'logos' => [
            ['iso_639_1' => 'pl', 'file_path' => '/pl-logo.png'],
            ['iso_639_1' => 'en', 'file_path' => '/en-logo.png'],
        ],
    ];

    return $data;
}

/**
 * The seasons of the Game of Thrones fixture by number, as their own
 * endpoints serve them.
 *
 * @return array<int, array<string, mixed>>
 */
function tmdbShowSeasons(): array
{
    return [0 => jsonFixture('tmdb/season0'), 1 => jsonFixture('tmdb/season'), 2 => jsonFixture('tmdb/season2')];
}

/**
 * TMDB's answer for a show (the Game of Thrones fixture by default) that also
 * appends each season it is asked for (`append_to_response=season/N`), bare,
 * the way a show's whole tree is fetched in one request.
 *
 * @param  array<string, mixed>|null  $show
 * @param  array<int, array<string, mixed>>|null  $seasons  by number; {@see tmdbShowSeasons()} by default
 */
function tmdbShowAnswer(?array $show = null, ?array $seasons = null): Closure
{
    $show ??= jsonFixture('tmdb/tv');
    $seasons ??= tmdbShowSeasons();

    return function (Request $request) use ($show, $seasons) {
        $body = $show;
        $appended = $request->data()['append_to_response'] ?? '';

        foreach (explode(',', is_string($appended) ? $appended : '') as $part) {
            if (preg_match('#^season/(\d+)$#', $part, $match) === 1 && isset($seasons[(int) $match[1]])) {
                // An appended season comes without its own appends.
                $body[$part] = array_diff_key($seasons[(int) $match[1]], array_flip(['videos', 'aggregate_credits', 'watch/providers']));
            }
        }

        return Http::response($body);
    };
}

/**
 * TMDB's search knowing titles by the exact query: each answers with its one
 * result, any other query with none.
 *
 * @param  array<string, array<string, mixed>>  $results  query => one `search/multi` result
 */
function tmdbSearchAnswer(array $results): Closure
{
    return function (Request $request) use ($results) {
        $result = $results[$request->data()['query'] ?? ''] ?? null;

        return Http::response(['page' => 1, 'results' => $result === null ? [] : [$result], 'total_pages' => 1, 'total_results' => $result === null ? 0 : 1]);
    };
}

/**
 * Game of Thrones as the fixtures have it, season 1 answering whatever
 * `$season1` holds at the moment it is asked.
 *
 * @param  array<string, mixed>  $season1
 */
function fakeShowWithSeason1(array &$season1): void
{
    Http::fake(function (Request $request) use (&$season1) {
        $url = $request->url();

        foreach (providerDictionaryFakes() as $pattern => $response) {
            if (Str::is($pattern, preg_replace('#^https?://#', '', $url))) {
                return $response;
            }
        }

        return match (true) {
            str_contains($url, '/tv/1399/season/0') => Http::response(jsonFixture('tmdb/season0')),
            str_contains($url, '/tv/1399/season/1') => Http::response($season1),
            str_contains($url, '/tv/1399/season/2') => Http::response(jsonFixture('tmdb/season2')),
            str_contains($url, '/tv/1399') => tmdbShowAnswer(seasons: array_replace(tmdbShowSeasons(), [1 => $season1]))($request),
            default => Http::response([], 404),
        };
    });
}

/** A discover fake whose catalog is `$totalPages` pages of one title each. */
function fakeDiscover(int $totalPages): Closure
{
    return function ($request) use ($totalPages) {
        preg_match('/[?&]page=(\d+)/', $request->url(), $matches);

        $page = (int) ($matches[1] ?? 1);
        $movie = str_contains($request->url(), 'discover/movie');

        // The upcoming slice (a date floor) is not what is being counted here.
        if (str_contains($request->url(), 'gte')) {
            return Http::response(['page' => 1, 'total_pages' => 1, 'results' => []]);
        }

        return Http::response([
            'page' => $page,
            'total_pages' => $totalPages,
            'results' => [[
                'id' => ($movie ? 1000 : 2000) + $page,
                $movie ? 'title' : 'name' => 'Title '.$page,
                $movie ? 'release_date' : 'first_air_date' => '2020-01-01',
                'poster_path' => '/p.jpg',
            ]],
        ]);
    };
}

/**
 * Flips a faked provider from healthy to dead mid-test. Http::fake() merges
 * its stubs instead of replacing them, so a second call could never take the
 * provider down — the switch has to live in the stub itself.
 */
function providerOutage(callable $healthy, int $status = 500): Closure
{
    $down = false;

    Http::fake(function ($request) use (&$down, $healthy, $status) {
        if ($down) {
            return Http::response([], $status);
        }

        return $healthy($request);
    });

    return function () use (&$down): void {
        $down = true;

        // The provider caches its own responses; a cached page would never
        // reach the failing transport.
        Cache::flush();
    };
}

/** A SPARQL answer naming each Wikidata item's id under the variable. */
function wikidataIdsAnswer(string $variable, array $ids): array
{
    return ['results' => ['bindings' => array_map(fn (string $item, string $id): array => [
        'item' => ['type' => 'uri', 'value' => "http://www.wikidata.org/entity/{$item}"],
        $variable => ['type' => 'literal', 'value' => $id],
    ], array_keys($ids), $ids)]];
}
