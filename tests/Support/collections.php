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
