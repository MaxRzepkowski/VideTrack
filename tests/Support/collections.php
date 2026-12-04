<?php

use App\Jobs\RefreshCollections;
use App\Models\MediaList;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

// A provider collection as the collection pages and the weekly refresh meet it.

/**
 * The Matrix saga at TMDB, optionally grown by a fourth part on the second
 * fetch — materialization first, then whatever the refresh task sees; no
 * second answer is the saga gone from TMDB.
 *
 * @param  list<array<string, mixed>>|null  $second
 * @return array<string, mixed>
 */
function matrixSequence(?array $second): array
{
    $parts = [
        ['id' => 603, 'title' => 'The Matrix', 'poster_path' => '/m1.jpg', 'release_date' => '1999-03-30'],
        ['id' => 604, 'title' => 'The Matrix Reloaded', 'poster_path' => '/m2.jpg', 'release_date' => '2003-05-15'],
    ];

    $collection = fn (array $with) => [
        'id' => 2344,
        'name' => 'The Matrix Collection',
        'overview' => 'The saga of Neo.',
        'backdrop_path' => '/collection-backdrop.jpg',
        'parts' => $with,
    ];

    return [
        '*/collection/2344*' => $second === null
            ? Http::sequence()->push($collection($parts))->whenEmpty(Http::response(['status_code' => 34, 'status_message' => 'not found'], 404))
            : Http::sequence()->push($collection($parts))->push($collection($second))->whenEmpty(Http::response($collection($second))),
        '*/movie/603*' => Http::response($parts[0]),
        '*/movie/604*' => Http::response($parts[1]),
        '*/movie/624860*' => Http::response(['id' => 624860, 'title' => 'The Matrix Resurrections', 'poster_path' => '/m4.jpg', 'release_date' => '2027-12-22']),
    ];
}

/** Materializes the saga for $user and returns its list. */
function openMatrix(User $user): MediaList
{
    test()->actingAs($user)->get(route('collections.show', ['provider' => 'tmdb', 'ref' => '2344']));

    return MediaList::query()->collections()->sole();
}

/** The weekly task, run against provider responses that outlived the cache. */
function runRefresh(): void
{
    Cache::flush();
    RefreshCollections::queueTask();
}

/**
 * @param  list<array{id: int, title: string, release_date: string}>  $parts
 * @return array<string, mixed>
 */
function tmdbCollection(array $parts = []): array
{
    return [
        'id' => 2344,
        'name' => 'The Matrix Collection',
        'overview' => 'The saga of Neo.',
        'poster_path' => '/collection-poster.jpg',
        'backdrop_path' => '/collection-backdrop.jpg',
        // A saga carries a gallery like a title does, on the same sub-request.
        'images' => [
            'backdrops' => [['file_path' => '/gallery-backdrop-1.jpg'], ['file_path' => '/gallery-backdrop-2.jpg']],
            'posters' => [['file_path' => '/gallery-poster-1.jpg']],
        ],
        'parts' => $parts !== [] ? $parts : [
            // Deliberately out of release order — the list must sort them.
            ['id' => 604, 'title' => 'The Matrix Reloaded', 'poster_path' => '/m2.jpg', 'release_date' => '2003-05-15'],
            ['id' => 603, 'title' => 'The Matrix', 'poster_path' => '/m1.jpg', 'release_date' => '1999-03-30'],
            ['id' => 605, 'title' => 'The Matrix Revolutions', 'poster_path' => '/m3.jpg', 'release_date' => '2003-11-05'],
        ],
    ];
}
