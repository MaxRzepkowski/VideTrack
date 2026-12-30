<?php

use App\Actions\Media\BuildWatchStats;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;

test('a future entry stays in history and enters cached statistics on the viewer’s day', function () {
    $user = User::factory()->create(['preferences' => ['timezone' => 'America/Los_Angeles']]);
    Sanctum::actingAs($user, ['read']);
    $film = MediaItem::factory()->movie()->create(['runtime' => 80]);
    Play::factory()->for($user)->for($film, 'mediaItem')->create(['watched_at' => '2026-10-11 20:00:00']);
    projectLibrary($user);

    foreach (['2026-10-11 06:59:00' => 0, '2026-10-11 07:00:00' => 1] as $at => $count) {
        $this->travelTo(CarbonImmutable::parse($at, 'UTC'));
        expect(app(BuildWatchStats::class)->execute($user)['movie']->plays)->toBe($count);
        foreach (['all', '2026'] as $period) {
            $this->getJson(route('api.v1.statistics.index', ['period' => $period]))
                ->assertOk()->assertJsonPath('data.summary.time.total', 80 * $count)
                ->assertJsonPath('data.titles.completed.total', $count)
                ->assertJsonPath('data.years', $count ? [2026] : []);
            $url = route('api.v1.statistics.show', ['section' => 'activity', 'period' => $period]);
            $activity = $this->getJson($url)->assertOk()->assertJsonPath('data.completions', $count)->json('data');
            expect(array_sum($activity['series'][0]['counts'] ?? []))->toBe($count);
            $this->getJson($url)->assertOk()->assertJsonPath('data', $activity);
        }
    }

    expect($user->plays()->sole()->watched_at->toDateTimeString())->toBe('2026-10-11 20:00:00');
});

test('a genre estimates all its pages together even when the titles round up separately', function () {
    enableBooksModule();
    $user = User::factory()->create(['preferences' => ['reading_pace_pages' => 40]]);
    Sanctum::actingAs($user, ['read']);
    $books = MediaItem::factory()->book()->count(2)->create(['metadata' => ['genres' => ['Mystery']]]);
    foreach ($books as $book) {
        Play::factory()->for($user)->for($book, 'mediaItem')->create(['amount' => 101]);
    }
    projectLibrary($user);

    $filter = ['section' => 'taste', 'period' => 'all'];
    $this->getJson(route('api.v1.statistics.show', $filter))
        ->assertOk()->assertJsonPath('data.top.0.estimatedMinutes', 152)->assertJsonPath('data.genres.0.amount', 303);
    $this->getJson(route('api.v1.statistics.show', $filter + ['type' => 'book']))
        ->assertOk()->assertJsonPath('data.genres.0.amount', 202);
});

test('reading estimates round once per unit alongside time watched and played', function () {
    enableBooksModule();
    enableGamesModule();
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC', 'reading_pace_pages' => 40]]);
    Sanctum::actingAs($user, ['read']);
    $book = MediaItem::factory()->book()->create();
    $film = MediaItem::factory()->movie()->create(['runtime' => 90]);
    $game = MediaItem::factory()->game()->create();
    Play::factory()->for($user)->for($book, 'mediaItem')->count(9)->create(['amount' => 101]);
    Play::factory()->for($user)->for($book, 'mediaItem')->dropped()->create(['amount' => 101]);
    Play::factory()->for($user)->for($film, 'mediaItem')->create();
    Play::factory()->for($user)->for($game, 'mediaItem')->dropped()->create(['amount' => 50]);
    projectLibrary($user);

    foreach ([null, 'book'] as $type) {
        $filter = ['period' => 'all', 'type' => $type];
        $logged = $type === null ? 140 : 0;
        $this->getJson(route('api.v1.statistics.index', $filter))
            ->assertOk()->assertJsonPath('data.tiles.book.amount', 1010)
            ->assertJsonPath('data.tiles.book.estimatedMinutes', 1515)
            ->assertJsonPath('data.summary.readingMinutes', 1515)
            ->assertJsonPath('data.summary.time.total', 1515 + $logged);
        $this->getJson(route('api.v1.statistics.show', $filter + ['section' => 'activity']))
            ->assertOk()->assertJsonPath('data.watchMinutes', $logged)->assertJsonPath('data.readingMinutes', 1515);
        $this->getJson(route('api.v1.statistics.show', $filter + ['section' => 'taste']))
            ->assertOk()->assertJsonPath('data.top.0.estimatedMinutes', 1515)
            ->assertJsonPath('data.top.0.amount', $type === null ? 1515 : 1010);
    }
});
