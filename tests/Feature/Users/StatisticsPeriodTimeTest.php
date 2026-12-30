<?php

use App\Actions\Media\BuildWatchStats;
use App\Actions\Users\UpdatePreferences;
use App\Enums\ActivityGrouping;
use App\Enums\ActivitySort;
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

test('a change of zone keeps the diary day and moves only the timed viewing across New Year', function () {
    $user = User::factory()->create(['preferences' => ['timezone' => 'Pacific/Pago_Pago']]);
    $diary = MediaItem::factory()->movie()->create(['runtime' => 80]);
    $timed = MediaItem::factory()->movie()->create(['runtime' => 45]);
    Play::factory()->for($user)->for($diary, 'mediaItem')->onDay('2025-12-31')->create();
    Play::factory()->for($user)->for($timed, 'mediaItem')->create(['watched_at' => '2025-12-31 12:00:00']);
    projectLibrary($user);

    foreach (['Pacific/Pago_Pago' => 125, 'Pacific/Kiritimati' => 80] as $zone => $minutes) {
        app(UpdatePreferences::class)->execute($user, ['timezone' => $zone]);
        expect($user->refresh()->preferences->effectiveTimezone())->toBe($zone);
        $history = $this->actingAs($user, 'web')->get(route('users.history', [
            'user' => $user->username, 'type' => 'movie', 'from' => '2025-12-31', 'to' => '2025-12-31',
        ]))->assertOk()->inertiaProps();
        expect($history['dayTotals'])->toBe(['2025-12-31' => ['watch' => $minutes]])
            ->and(array_column($history['entries'], 'day'))->toBe(array_fill(0, $minutes === 125 ? 2 : 1, '2025-12-31'));
        $filter = ['period' => '2025', 'type' => 'movie'];
        $this->getJson(route('api.v1.statistics.index', $filter))->assertOk()
            ->assertJsonPath('data.tiles.movie.amount', $minutes)
            ->assertJsonPath('data.summary.time.total', $minutes);
        $activity = $this->getJson(route('api.v1.statistics.show', $filter + ['section' => 'activity']))->assertOk()
            ->assertJsonPath('data.watchMinutes', $minutes)->json('data');
        expect(array_sum($activity['series'][0]['counts']))->toBe(count($history['entries']));
    }

    $entries = $this->actingAs($user, 'web')->get(route('users.history', ['user' => $user->username]))->assertOk()->inertiaProps('entries');
    expect(array_column($entries, 'day'))->toBe(['2026-01-01', '2025-12-31'])
        ->and($entries[0]['at'])->toBe('2025-12-31T12:00:00+00:00');
});

test('the last diary episode finishes its show in the same year on the chart and both history views', function () {
    $user = User::factory()->create(['preferences' => ['timezone' => 'Pacific/Kiritimati']]);
    $show = makeShowTree([1 => ['2021-01-01']]);
    Play::factory()->for($user)->for(episodeOf($show, 1, 1), 'mediaItem')->onDay('2025-12-31')->create();
    projectLibrary($user);
    $this->actingAs($user);
    $filter = ['user' => $user->username, 'from' => '2025-12-31', 'to' => '2025-12-31'];
    $this->get(route('users.history', $filter + ['type' => 'show']))->assertOk()->assertInertia(
        fn ($page) => $page->where('entries.0.day', '2025-12-31')
    );
    foreach (['show', 'episode'] as $type) {
        $entry = $this->get(route('users.history', $filter + ['type' => $type, 'sort' => ActivitySort::Completions->value, 'group' => ActivityGrouping::Grid->value]))
            ->assertOk()->inertiaProps('entries.0');
        expect($entry['completions'])->toBe(1)
            ->and(CarbonImmutable::parse($entry['at'])->setTimezone('Pacific/Kiritimati')->toDateString())->toBe('2025-12-31');
    }

    $this->getJson(route('api.v1.statistics.index', ['period' => '2025']))
        ->assertOk()->assertJsonPath('data.titles.completed.total', 1);
});

test('a diary entry belongs to today across the date line while an exact stamp can still be tomorrow', function () {
    $this->travelTo(CarbonImmutable::parse('2025-12-30 11:00:00', 'UTC'));
    $user = User::factory()->create(['preferences' => ['timezone' => 'Pacific/Kiritimati']]);
    $film = MediaItem::factory()->movie()->create(['runtime' => 80]);
    Play::factory()->for($user)->for($film, 'mediaItem')->onDay('2025-12-31')->create();
    Play::factory()->for($user)->for($film, 'mediaItem')->create(['watched_at' => '2025-12-31 12:00:00']);
    projectLibrary($user);

    expect(app(BuildWatchStats::class)->execute($user)['movie']->amount)->toBe(80);
    $this->travel(1)->day();
    expect(app(BuildWatchStats::class)->execute($user)['movie']->amount)->toBe(160);
});

test('a diary day and a timed part finish the series once in the later local year', function (string $time) {
    $user = User::factory()->create(['preferences' => ['timezone' => 'Pacific/Kiritimati']]);
    $show = makeShowTree([1 => ['2021-01-01', '2021-01-02']]);
    Play::factory()->for($user)->for(episodeOf($show, 1, 1), 'mediaItem')->onDay('2025-12-31')->create();
    Play::factory()->for($user)->for(episodeOf($show, 1, 2), 'mediaItem')->create(['watched_at' => $time]);
    projectLibrary($user);
    Sanctum::actingAs($user, ['read']);

    foreach ([2025 => 0, 2026 => 1] as $year => $count) {
        $this->getJson(route('api.v1.statistics.index', ['period' => $year]))
            ->assertOk()->assertJsonPath('data.titles.completed.total', $count);
    }
})->with(['2025-12-31 12:00:00', '2025-12-31 11:00:00']);
