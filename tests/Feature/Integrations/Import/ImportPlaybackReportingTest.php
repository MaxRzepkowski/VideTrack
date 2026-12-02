<?php

use App\Enums\TaskRunStatus;
use App\Integrations\Import\Data\ImportInput;
use App\Integrations\Import\Data\ImportSelection;
use App\Integrations\Import\ImportSourceRegistry;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

const PLAYBACK_REPORTING_FIXTURE = 'PlaybackReportingBackup-20240510-120000.tsv';

const PLAYBACK_REPORTING_ME = '3f2a9c1e0b7d4e6f8a1b2c3d4e5f6a7b';

/**
 * The fixture's titles in the catalog with their runtimes, and TMDB's
 * search knowing them by name.
 *
 * @return array{matrix: MediaItem, pilot: MediaItem, lostReel: MediaItem}
 */
function playbackReportingCatalog(): array
{
    $show = MediaItem::factory()->show()->create(['provider_ref' => '1396', 'title' => 'Breaking Bad']);
    $season = MediaItem::factory()->season($show, 1)->create();

    $catalog = [
        'matrix' => MediaItem::factory()->movie()->create(['provider_ref' => '603', 'title' => 'The Matrix', 'runtime' => 136]),
        'pilot' => MediaItem::factory()->episode($season, 1, '2008-01-20')->create(['runtime' => 58]),
        'lostReel' => MediaItem::factory()->movie()->create(['provider_ref' => '999001', 'title' => 'Lost Reel', 'runtime' => null]),
    ];

    Http::fake(['*/search/multi*' => tmdbSearchAnswer([
        'The Matrix' => ['id' => 603, 'media_type' => 'movie', 'title' => 'The Matrix', 'release_date' => '1999-03-31'],
        'Breaking Bad' => ['id' => 1396, 'media_type' => 'tv', 'name' => 'Breaking Bad', 'first_air_date' => '2008-01-20'],
        'Lost Reel' => ['id' => 999001, 'media_type' => 'movie', 'title' => 'Lost Reel', 'release_date' => '2001-01-01'],
    ])]);

    return $catalog;
}

test('a Playback Reporting backup offers the server\'s users, none of them ticked', function () {
    $manifest = app(ImportSourceRegistry::class)->get('jellyfin-playback-reporting')
        ->analyze(ImportInput::file(base_path('tests/Fixtures/transfer/jellyfin/'.PLAYBACK_REPORTING_FIXTURE)));

    expect($manifest->valid)->toBeTrue()
        ->and(array_map(fn ($category) => $category->preselected, $manifest->categories))->each->toBeFalse()
        // Music is not tracked, and a line of the wrong width is not the plugin's.
        ->and(array_map(fn ($category) => [$category->key, $category->count], $manifest->categories))->toBe([
            [PLAYBACK_REPORTING_ME, 5],
            ['0123456789abcdef0123456789abcdef', 1],
        ]);
});

test('a Playback Reporting backup brings over the chosen user\'s playbacks that cover the runtime', function () {
    $user = User::factory()->create();
    $catalog = playbackReportingCatalog();

    putTransferFixture('jellyfin', PLAYBACK_REPORTING_FIXTURE);
    $taskRun = runImportFile($user, 'jellyfin-playback-reporting', 'imports/'.PLAYBACK_REPORTING_FIXTURE, new ImportSelection([PLAYBACK_REPORTING_ME]));

    expect($taskRun->status)->toBe(TaskRunStatus::Success)
        ->and($taskRun->summary)->toContain('plays: 2', 'unrecognized entries: 1, skipped for another reason: 2')
        ->and($taskRun->errors)->toBe([
            // 600 seconds of a 136-minute film.
            'The Matrix: the playback covers 7% of the runtime, short of '.config('tracker.scrobble.completion_threshold').'% and of its last few minutes.',
            'Breaking Bad - s00e00 - Behind the Scenes: no season and episode number in the name.',
            'Lost Reel: the runtime is unknown, so the playback cannot count as watched.',
        ]);

    expect($user->plays()->where('media_item_id', $catalog['matrix']->id)->value('watched_at')->toDateTimeString())->toBe('2024-05-01 21:03:11')
        // The episode is its show's, found by the show's name, by its numbers.
        ->and($user->plays()->where('media_item_id', $catalog['pilot']->id)->exists())->toBeTrue()
        // Nobody else's viewing came along.
        ->and(Play::query()->count())->toBe(2);
});

test('a playback that reached the title\'s closing minutes counts short of the threshold', function () {
    $user = User::factory()->create();
    $catalog = playbackReportingCatalog();
    // The 600-second playback, of a film two minutes longer: stopped in its credits.
    $catalog['matrix']->update(['runtime' => 12]);

    putTransferFixture('jellyfin', PLAYBACK_REPORTING_FIXTURE);
    runImportFile($user, 'jellyfin-playback-reporting', 'imports/'.PLAYBACK_REPORTING_FIXTURE, new ImportSelection([PLAYBACK_REPORTING_ME]));

    expect($user->plays()->where('media_item_id', $catalog['matrix']->id)->count())->toBe(2);
});

test('an episode stopped in its credits counts once the next one starts soon after, and is not reported as too short', function (bool $newestFirst) {
    $user = User::factory()->create();
    $show = MediaItem::factory()->show()->create(['provider_ref' => '1396', 'title' => 'Breaking Bad']);
    $season = MediaItem::factory()->season($show, 1)->create();
    $pilot = MediaItem::factory()->episode($season, 1, '2008-01-20')->create(['runtime' => 58]);
    MediaItem::factory()->episode($season, 2, '2008-01-27')->create(['runtime' => 48]);
    Http::fake(['*/search/multi*' => tmdbSearchAnswer(['Breaking Bad' => ['id' => 1396, 'media_type' => 'tv', 'name' => 'Breaking Bad', 'first_air_date' => '2008-01-20']])]);
    // Two thirds of the pilot, then the next episode a minute after it stopped.
    $lines = [
        "2024-05-04 22:00:00.0000000\t".PLAYBACK_REPORTING_ME."\tb1\tEpisode\tBreaking Bad - s01e01 - Pilot\tDirectPlay\tJellyfin Web\tFirefox\t2400",
        "2024-05-04 22:41:00.0000000\t".PLAYBACK_REPORTING_ME."\tb2\tEpisode\tBreaking Bad - s01e02 - Cat's in the Bag\tDirectPlay\tJellyfin Web\tFirefox\t2700",
    ];
    Storage::disk('local')->put('imports/backup.tsv', implode("\n", $newestFirst ? array_reverse($lines) : $lines)."\n");

    $taskRun = runImportFile($user, 'jellyfin-playback-reporting', 'imports/backup.tsv', new ImportSelection([PLAYBACK_REPORTING_ME]));

    expect($taskRun->errors)->toBeEmpty()
        ->and($user->plays()->where('media_item_id', $pilot->id)->sole()->watched_at->toDateTimeString())->toBe('2024-05-04 22:00:00')
        ->and($user->plays()->count())->toBe(2);
})->with([
    'oldest first' => [false],
    'newest first' => [true],
]);

test('an episode stopped in its credits that the webhook logged before the next one came is skipped as a duplicate', function () {
    $user = User::factory()->create();
    $show = MediaItem::factory()->show()->create(['provider_ref' => '1396', 'title' => 'Breaking Bad']);
    $season = MediaItem::factory()->season($show, 1)->create();
    $pilot = MediaItem::factory()->episode($season, 1, '2008-01-20')->create(['runtime' => 58]);
    MediaItem::factory()->episode($season, 2, '2008-01-27')->create(['runtime' => 48]);
    Http::fake(['*/search/multi*' => tmdbSearchAnswer(['Breaking Bad' => ['id' => 1396, 'media_type' => 'tv', 'name' => 'Breaking Bad', 'first_air_date' => '2008-01-20']])]);
    $selection = new ImportSelection([PLAYBACK_REPORTING_ME]);

    // The first backup ends with the pilot stopped in its credits.
    Storage::disk('local')->put('imports/backup.tsv', "2024-05-04 22:00:00.0000000\t".PLAYBACK_REPORTING_ME."\tb1\tEpisode\tBreaking Bad - s01e01 - Pilot\tDirectPlay\tJellyfin Web\tFirefox\t2400\n");
    runImportFile($user, 'jellyfin-playback-reporting', 'imports/backup.tsv', $selection);
    Play::factory()->for($user)->create(['media_item_id' => $pilot->id, 'watched_at' => '2024-05-04 22:40:00']);
    projectLibrary($user);

    // The next one brings the second episode, which makes the pilot count.
    Storage::disk('local')->put('imports/backup.tsv', "2024-05-04 22:41:00.0000000\t".PLAYBACK_REPORTING_ME."\tb2\tEpisode\tBreaking Bad - s01e02 - Cat's in the Bag\tDirectPlay\tJellyfin Web\tFirefox\t2700\n");
    $again = runImportFile($user, 'jellyfin-playback-reporting', 'imports/backup.tsv', $selection);

    expect($again->summary)->toContain('Imported plays: 1,', 'Skipped as duplicates of entries logged around the same time – plays: 1.')
        ->and($user->plays()->where('media_item_id', $pilot->id)->count())->toBe(1);
});

test('a playback the webhook already logged minutes apart is not a second viewing', function () {
    $user = User::factory()->create();
    $catalog = playbackReportingCatalog();
    Play::factory()->for($user)->create(['media_item_id' => $catalog['matrix']->id, 'watched_at' => '2024-05-01 23:20:00']);
    projectLibrary($user);

    putTransferFixture('jellyfin', PLAYBACK_REPORTING_FIXTURE);
    runImportFile($user, 'jellyfin-playback-reporting', 'imports/'.PLAYBACK_REPORTING_FIXTURE, new ImportSelection([PLAYBACK_REPORTING_ME]));

    expect($user->plays()->where('media_item_id', $catalog['matrix']->id)->count())->toBe(1);
});

test('importing the same backup twice adds nothing', function () {
    $user = User::factory()->create();
    playbackReportingCatalog();
    $selection = new ImportSelection([PLAYBACK_REPORTING_ME]);

    putTransferFixture('jellyfin', PLAYBACK_REPORTING_FIXTURE);
    runImportFile($user, 'jellyfin-playback-reporting', 'imports/'.PLAYBACK_REPORTING_FIXTURE, $selection);
    putTransferFixture('jellyfin', PLAYBACK_REPORTING_FIXTURE);
    $again = runImportFile($user, 'jellyfin-playback-reporting', 'imports/'.PLAYBACK_REPORTING_FIXTURE, $selection);

    // The same entries met again, not viewings another record holds.
    expect($again->summary)->toContain('plays: 0', 'Already in your library – plays:')
        ->not->toContain('duplicates');
});

test('a CSV is not a Playback Reporting backup', function () {
    $manifest = app(ImportSourceRegistry::class)->get('jellyfin-playback-reporting')
        ->analyze(ImportInput::file(base_path('tests/Fixtures/transfer/imdb/list.csv')));

    expect($manifest->valid)->toBeFalse()
        ->and($manifest->error)->toBe('The file is not a Playback Reporting backup, or it holds no films or episodes.');
});
