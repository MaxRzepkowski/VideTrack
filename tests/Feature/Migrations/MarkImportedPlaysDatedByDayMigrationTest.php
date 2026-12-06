<?php

use App\Integrations\Anime\AnilistSource;
use App\Integrations\Anime\KitsuSource;
use App\Integrations\Anime\MalListSource;
use App\Integrations\Anime\MalXmlSource;
use App\Integrations\AnimePlanet\AnimePlanetJsonSource;
use App\Integrations\Backloggd\BackloggdCsvSource;
use App\Integrations\BookWyrm\BookWyrmCsvSource;
use App\Integrations\Goodreads\GoodreadsCsvSource;
use App\Integrations\Grouvee\GrouveeCsvSource;
use App\Integrations\Hardcover\HardcoverLibrarySource;
use App\Integrations\Hltb\HltbCsvSource;
use App\Integrations\Letterboxd\LetterboxdZipSource;
use App\Integrations\LibraryThing\LibraryThingTsvSource;
use App\Integrations\MangaBaka\MangaBakaSource;
use App\Integrations\StoryGraph\StoryGraphCsvSource;
use App\Integrations\Yamtrack\YamtrackSource;
use App\Library\MutationSource;
use App\Library\PlayDatePrecision;
use App\Models\Play;
use Illuminate\Database\Migrations\Migration;

function markImportedPlaysDatedByDay(): Migration
{
    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_06_000002_mark_imported_plays_dated_by_day.php');

    return $migration;
}

test('a viewing a history dated by day alone, on its noon, is marked a day', function (string $code) {
    $play = Play::factory()->create(['source' => MutationSource::import($code)->value(), 'watched_at' => '2024-03-01 12:00:00']);
    projectEveryLibrary();

    markImportedPlaysDatedByDay()->up();

    expect($play->refresh()->date_precision)->toBe(PlayDatePrecision::Day);
})->with([
    LetterboxdZipSource::CODE, GoodreadsCsvSource::CODE, StoryGraphCsvSource::CODE, BookWyrmCsvSource::CODE,
    HardcoverLibrarySource::CODE, MangaBakaSource::CODE, AnimePlanetJsonSource::CODE, LibraryThingTsvSource::CODE,
    GrouveeCsvSource::CODE, BackloggdCsvSource::CODE, HltbCsvSource::CODE, MalXmlSource::CODE, MalListSource::CODE,
    AnilistSource::CODE, KitsuSource::CODE,
]);

test('any other viewing stays a moment, and going back makes every one a moment again', function () {
    $diary = MutationSource::import(LetterboxdZipSource::CODE)->value();
    $byDay = Play::factory()->create(['source' => $diary, 'watched_at' => '2024-03-01 12:00:00']);
    $withHour = Play::factory()->create(['source' => $diary, 'watched_at' => '2024-03-01 21:00:00']);
    $eitherAge = Play::factory()->create(['source' => MutationSource::import(YamtrackSource::CODE)->value(), 'watched_at' => '2024-03-01 12:00:00']);
    $click = Play::factory()->create(['source' => MutationSource::ui()->value(), 'watched_at' => '2024-03-01 12:00:00']);
    projectEveryLibrary();

    $migration = markImportedPlaysDatedByDay();
    $migration->up();

    expect(Play::query()->orderBy('id')->pluck('date_precision', 'id')->all())->toBe([
        $byDay->id => PlayDatePrecision::Day,
        $withHour->id => PlayDatePrecision::Exact,
        $eitherAge->id => PlayDatePrecision::Exact,
        $click->id => PlayDatePrecision::Exact,
    ]);

    $migration->down();

    expect(Play::query()->where('date_precision', PlayDatePrecision::Day->value)->exists())->toBeFalse();
});
