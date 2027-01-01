<?php

use App\Integrations\Trakt\TraktZipSource;
use App\Library\MutationSource;
use App\Models\Play;
use Illuminate\Database\Migrations\Migration;

function clearEpochDatesOfTraktViewings(): Migration
{
    /** @var Migration $migration */
    $migration = require database_path('migrations/2027_01_01_000002_clear_epoch_dates_of_trakt_viewings.php');

    return $migration;
}

test('a viewing imported from Trakt on the epoch loses its date, whatever clock it was stored on', function () {
    $trakt = MutationSource::import(TraktZipSource::CODE)->value();
    $epochs = [
        'utc' => '1970-01-01 00:00:00',
        'east of Greenwich' => '1970-01-01 13:00:00',
        'west of Greenwich' => '1969-12-31 16:00:00',
    ];
    $cleared = array_map(fn (string $at): int => Play::factory()->create(['source' => $trakt, 'watched_at' => $at])->id, $epochs);
    $dated = Play::factory()->create(['source' => $trakt, 'watched_at' => '2016-05-01 20:00:00']);
    $typed = Play::factory()->create(['source' => MutationSource::ui()->value(), 'watched_at' => '1970-01-01 00:00:00']);

    clearEpochDatesOfTraktViewings()->up();

    expect(Play::query()->whereNull('watched_at')->pluck('id')->all())->toEqualCanonicalizing(array_values($cleared))
        ->and($dated->refresh()->watched_at?->toDateString())->toBe('2016-05-01')
        ->and($typed->refresh()->watched_at?->toDateString())->toBe('1970-01-01');

    clearEpochDatesOfTraktViewings()->down();
    projectEveryLibrary();

    expect(Play::query()->whereNull('watched_at')->exists())->toBeFalse();
});
