<?php

use App\Models\MediaItem;
use Illuminate\Database\Migrations\Migration;

test('a stored broadcast time on another day than the episode\'s air date is cleared, one within a day stays', function () {
    instanceTimezone('Europe/Warsaw');
    $season = MediaItem::factory()->season(MediaItem::factory()->show()->create(), 1)->create();
    // 21:00 in New York on the air date: 03:00 the next day on a Warsaw clock, 01:00 in UTC.
    $evening = MediaItem::factory()->episode($season, 1, '2026-03-09')->create(['release_time' => '2026-03-10 02:00:00']);
    $weekEarlier = MediaItem::factory()->episode($season, 2, '2026-03-16')->create(['release_time' => '2026-03-10 02:00:00']);
    $untimed = MediaItem::factory()->episode($season, 3, '2026-03-23')->create();

    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_20_000001_clear_air_times_off_their_dates.php');
    $migration->up();

    expect($evening->refresh()->release_time?->toIso8601String())->toBe('2026-03-10T02:00:00+01:00')
        ->and($weekEarlier->refresh()->release_time)->toBeNull()
        ->and($untimed->refresh()->release_time)->toBeNull();
});
