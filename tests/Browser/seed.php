<?php

use App\Actions\Library\AddToList;
use App\Actions\Library\MarkWatched;
use App\Library\Data\ListTarget;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.connections.sqlite.database') !== '/data/library.sqlite') {
    throw new LogicException('Expected an isolated browser database.');
}
Http::preventStrayRequests();
Date::setTestNow('2026-10-10 12:00:00');
fake()->seed(42);
$owner = User::factory()->create(['name' => 'Aleks Nowak', 'username' => 'aleks', 'locale' => 'pl', 'preferences' => ['timezone' => 'Europe/Warsaw']]);
$film = MediaItem::factory()->movie()->create(['title' => 'Człowiek z marmuru', 'runtime' => 165]);
app(MarkWatched::class)->execute($owner, $film, WatchedAt::now());
$films = MediaList::factory()->for($owner)->create(['title' => 'Filmy na wieczór', 'description' => 'Do obejrzenia w tym roku.']);
app(AddToList::class)->execute($owner, $films, ListTarget::item($film->id));
$reader = User::factory()->create(['name' => 'Alex', 'username' => 'alex', 'locale' => 'en']);
User::factory()->create(['name' => 'Robin', 'username' => 'robin', 'locale' => 'en']);
$game = MediaItem::factory()->game()->create(['title' => 'Cobalt', 'provider_ref' => '7346']);
$book = MediaItem::factory()->book()->create(['title' => 'The Hobbit', 'provider_ref' => '2459845']);
$list = MediaList::factory()->for($reader)->create(['title' => 'Favourites']);
foreach ([$game, $book] as $item) {
    app(AddToList::class)->execute($reader, $list, ListTarget::item($item->id));
}
foreach ([2, 90] as $minutes) {
    app(MarkWatched::class)->execute($reader, $game, WatchedAt::now(), $minutes);
}
app(MarkWatched::class)->execute($reader, $book, WatchedAt::now(), 400);

// Resolve paths in Laravel so the browser can reuse them on either loopback port.
$paths = [
    'search' => route('search', ['q' => 'Game of Thrones'], false),
    'firstSeason' => route('season.details', [1399, 1], false),
    'secondSeason' => route('season.details', [1399, 2], false),
    'history' => route('users.history', $reader->username, false),
    'favourites' => route('users.lists.show', [$reader->username, $list], false),
    'device' => route('settings.connections.device.begin', 'simkl', false),
    'poll' => route('settings.connections.device.poll', 'simkl', false),
    'ownerHistory' => route('users.history', $owner->username, false),
    'lists' => route('users.lists', $owner->username, false),
    'watchlist' => route('users.lists.show', [$owner->username, $owner->watchlist()], false),
    'films' => route('users.lists.show', [$owner->username, $films], false),
];
foreach (['dashboard', 'calendar', 'statistics', 'countdowns', 'notifications.index', 'follows.index', 'suggestions.index', 'settings.profile.edit', 'settings.preferences.edit', 'settings.tracking.edit', 'settings.channels.index', 'settings.integrations.index', 'settings.timezone.detected', 'login', 'ui.lists.store'] as $name) {
    $paths[$name] = route($name, absolute: false);
}
file_put_contents('/data/routes.json', json_encode($paths, JSON_THROW_ON_ERROR));
