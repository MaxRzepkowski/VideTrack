<?php

use App\Actions\Library\SyncListMembership;
use App\Actions\Media\RefreshTitle;
use App\Catalog\Data\LocalizedTitle;
use App\Catalog\DatePrecision;
use App\Catalog\TitleStore;
use App\Models\MediaItem;
use App\Models\User;
use App\Notifications\MediaEventPayload;
use App\Notifications\MediaEventType;
use App\Notifications\NotificationCopy;
use App\Tracking\MetadataChanges;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

/**
 * The events a refresh of `$item` yields once `$change` has landed on it.
 *
 * @param  array<string, mixed>  $change
 * @return list<MediaEventPayload>
 */
function renameEvents(MediaItem $item, array $change): array
{
    $detect = app(MetadataChanges::class);
    $before = $detect->snapshot($item->refresh());
    $item->update($change);

    return $detect->diff($item->refresh(), $before);
}

test('a title still to come that takes a new name is news, told with both names', function () {
    $movie = MediaItem::factory()->movie()->create(['title' => 'Untitled Marvel Project', 'release_date' => today()->addYear()->toDateString()]);

    $events = renameEvents($movie, ['title' => 'Avengers: Doomsday']);

    expect($events)->toHaveCount(1)
        ->and($events[0]->type)->toBe(MediaEventType::TitleChanged)
        ->and($events[0]->title())->toBe('Avengers: Doomsday')
        ->and($events[0]->oldTitle)->toBe('Untitled Marvel Project')
        ->and(app(NotificationCopy::class)->title($events[0], 'en'))->toBe('Untitled Marvel Project is now called Avengers: Doomsday')
        ->and(app(NotificationCopy::class)->title($events[0], 'pl'))->toBe('Untitled Marvel Project nazywa się teraz Avengers: Doomsday');
});

test('a title is still to come with no date, or with a date known only to a year not yet over', function () {
    enableGamesModule();
    $undated = MediaItem::factory()->movie()->create(['title' => 'Untitled Pixar Film', 'release_date' => null]);
    $thisYear = MediaItem::factory()->game()->create(['title' => 'Project Kestrel', 'release_date' => '2026-01-01', 'release_date_precision' => DatePrecision::Year]);

    expect(renameEvents($undated, ['title' => 'Hoppers']))->toHaveCount(1)
        ->and(renameEvents($thisYear, ['title' => 'Skyline Drift']))->toHaveCount(1);
});

test('renaming something already out is the catalog tidying up', function () {
    $movie = MediaItem::factory()->movie()->create(['title' => 'Star Wars', 'release_date' => '1977-05-25']);

    expect(renameEvents($movie, ['title' => 'Star Wars: Episode IV – A New Hope']))->toBe([]);
});

test('the same name spelled differently, or no name on either side, is not a rename', function (string $old, string $new) {
    $movie = MediaItem::factory()->movie()->create(['title' => $old, 'release_date' => today()->addYear()->toDateString()]);

    expect(renameEvents($movie, ['title' => $new]))->toBe([]);
})->with([
    'case and punctuation' => ['Spider-Man: Beyond the Spider-Verse', 'Spider-Man - Beyond The Spider-Verse'],
    'spacing' => ['The  Batman Part II', 'The Batman Part II'],
    'a name gone blank' => ['Untitled Marvel Project', ' '],
    'a name arriving from blank' => ['', 'Avengers: Doomsday'],
]);

test('a name read in another language than before is a translation arriving, not a rename', function () {
    $movie = MediaItem::factory()->movie()->create([
        'title' => 'Untitled Marvel Project',
        'release_date' => today()->addYear()->toDateString(),
        'localized_titles' => ['pl' => new LocalizedTitle('Projekt Marvela')],
    ]);

    // The card is written in English: the row's own name until an English version comes.
    expect(renameEvents($movie, ['localized_titles' => ['pl' => new LocalizedTitle('Projekt Marvela'), 'en' => new LocalizedTitle('Avengers: Doomsday')]]))->toBe([]);

    // The English version itself renamed is news.
    $events = renameEvents($movie, ['localized_titles' => ['pl' => new LocalizedTitle('Projekt Marvela'), 'en' => new LocalizedTitle('Avengers: Secret Wars')]]);

    expect($events)->toHaveCount(1)
        ->and($events[0]->oldTitle)->toBe('Avengers: Doomsday')
        ->and($events[0]->title())->toBe('Avengers: Secret Wars');
});

test('a name going back and forth tells of each name once', function () {
    $movie = MediaItem::factory()->movie()->create(['title' => 'Untitled Marvel Project', 'release_date' => today()->addYear()->toDateString()]);

    $first = renameEvents($movie, ['title' => 'Avengers: Doomsday'])[0];
    $back = renameEvents($movie, ['title' => 'Untitled Marvel Project'])[0];
    $again = renameEvents($movie, ['title' => 'Avengers: Doomsday'])[0];

    expect($first->key)->not->toBe($back->key)
        ->and($again->key)->toBe($first->key);
});

/**
 * Answers every request with `$movie` as it stands when the request is made.
 *
 * @param  array<string, mixed>  $movie
 */
function fakeUpcomingMovie(array &$movie): void
{
    Http::fake(function () use (&$movie) {
        return Http::response($movie);
    });
}

test('a refresh renaming a title on the Backlog tells whoever has not switched it off, once', function () {
    $movie = [...jsonFixture('tmdb/movie'), 'title' => 'Untitled Wachowski Project', 'original_title' => 'Untitled Wachowski Project', 'release_date' => today()->addYear()->toDateString(), 'release_dates' => ['results' => []]];
    fakeUpcomingMovie($movie);
    $item = app(TitleStore::class)->persist('movie', '603', 'en');

    $listening = User::factory()->create();
    $silenced = User::factory()->create(['preferences' => ['notify_title_changes' => false]]);

    foreach ([$listening, $silenced] as $user) {
        app(SyncListMembership::class)->execute($user, $item, [$user->watchlist()->id]);
    }

    $movie = [...$movie, 'title' => 'The Matrix', 'original_title' => 'The Matrix'];

    // A second refresh of the same name tells nothing new.
    foreach (range(1, 2) as $_) {
        Cache::flush();
        app(RefreshTitle::class)->execute($item->refresh(), 'en');
    }

    $news = $listening->notifications()->get()->map(fn ($notification): MediaEventPayload => MediaEventPayload::fromStored($notification->data));

    expect($news)->toHaveCount(1)
        ->and($news[0]->type)->toBe(MediaEventType::TitleChanged)
        ->and($news[0]->oldTitle)->toBe('Untitled Wachowski Project')
        ->and($news[0]->title())->toBe('The Matrix')
        ->and($silenced->notifications()->count())->toBe(0);
});

test('a refresh whose news breaks for one user still tells the others', function () {
    Exceptions::fake();
    $movie = [...jsonFixture('tmdb/movie'), 'title' => 'Untitled Wachowski Project', 'original_title' => 'Untitled Wachowski Project', 'release_date' => today()->addYear()->toDateString(), 'release_dates' => ['results' => []]];
    fakeUpcomingMovie($movie);
    $item = app(TitleStore::class)->persist('movie', '603', 'en');

    $first = User::factory()->create();
    $second = User::factory()->create();

    foreach ([$first, $second] as $user) {
        app(SyncListMembership::class)->execute($user, $item, [$user->watchlist()->id]);
    }

    DB::listen(function (QueryExecuted $query) use ($first): void {
        if (str_contains($query->sql, '"notification_memory"') && in_array($first->id, $query->bindings, true)) {
            throw new RuntimeException('Telling this user broke.');
        }
    });

    $movie = [...$movie, 'title' => 'The Matrix', 'original_title' => 'The Matrix'];
    Cache::flush();
    app(RefreshTitle::class)->execute($item->refresh(), 'en');

    expect($first->notifications()->count())->toBe(0)
        ->and($second->notifications()->count())->toBe(1);

    Exceptions::assertReported(RuntimeException::class);
});
