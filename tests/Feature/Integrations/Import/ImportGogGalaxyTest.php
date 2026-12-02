<?php

use App\Enums\MediaUserStatus;
use App\Enums\PlayOutcome;
use App\Enums\TaskRunStatus;
use App\Integrations\Import\Data\ImportInput;
use App\Integrations\Import\Data\ImportSelection;
use App\Integrations\Import\Data\ManifestCategory;
use App\Integrations\Import\ImportSourceRegistry;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

/*
 * GOG Galaxy is exercised on the shape in tests/Fixtures/transfer/gog-galaxy
 * (see the README there).
 */

beforeEach(function () {
    // More IGDB searches than its rate limiter lets through in a second.
    Sleep::fake(syncWithCarbon: true);
    enableGamesModule();
    // Any search answers Hollow Knight and Silksong.
    Http::fake(['api.igdb.com/v4/games' => Http::response(jsonFixture('igdb/search'))]);
});

test('every game goes on the GOG Galaxy list and every game with play time is played', function () {
    $manifest = app(ImportSourceRegistry::class)->get('gog-galaxy')
        ->analyze(ImportInput::file(base_path('tests/Fixtures/transfer/gog-galaxy/gameDB.csv')));

    // The hidden game is left out.
    expect(array_map(fn (ManifestCategory $category) => [$category->key, $category->count, $category->preselected], $manifest->categories))->toBe([
        ['library', 3, true],
        ['played', 2, true],
    ]);
});

test('the library alone puts every game on a list with the stars and logs no play', function () {
    $user = User::factory()->create();
    $knight = MediaItem::factory()->game()->create(['provider_ref' => '14593']);
    $silksong = MediaItem::factory()->game()->create(['provider_ref' => '115289']);

    $taskRun = runImportFile($user, 'gog-galaxy', putTransferFixture('gog-galaxy', 'gameDB.csv'), new ImportSelection(['library']));

    expect($taskRun->status)->toBe(TaskRunStatus::Success)
        ->and($taskRun->errors)->toBe(['Hollow: no match for an entry without ids, nor by name.'])
        ->and($user->lists()->where('title', 'GOG Galaxy')->firstOrFail()->items()->pluck('media_item_id')->all())->toBe([$knight->id, $silksong->id])
        ->and($user->ratings()->where('media_item_id', $knight->id)->value('rating'))->toBe(10)
        ->and($user->plays()->count())->toBe(0)
        ->and($user->mediaStates()->count())->toBe(0);
});

test('a game with play time is played once, with its time, on the day it was last played', function () {
    $user = User::factory()->create();
    $knight = MediaItem::factory()->game()->create(['provider_ref' => '14593']);
    $silksong = MediaItem::factory()->game()->create(['provider_ref' => '115289', 'release_date' => '2025-09-04']);

    runImportFile($user, 'gog-galaxy', putTransferFixture('gog-galaxy', 'gameDB.csv'), new ImportSelection(['played']));

    $play = $user->plays()->where('media_item_id', $knight->id)->sole();

    expect($play->outcome)->toBe(PlayOutcome::Completed)
        ->and($play->amount)->toBe(1820)
        ->and($play->watched_at->toDateTimeString())->toBe('2024-03-09 23:02:13')
        // Galaxy never noted a launch: the play takes the release date.
        ->and($user->plays()->where('media_item_id', $silksong->id)->sole()->watched_at->toDateString())->toBe('2025-09-04')
        ->and($user->mediaStates()->where('status', MediaUserStatus::InProgress)->exists())->toBeFalse()
        ->and($user->lists()->where('title', 'GOG Galaxy')->exists())->toBeFalse();
});

test('importing the same GOG Galaxy library twice adds nothing', function () {
    $user = User::factory()->create();
    MediaItem::factory()->game()->create(['provider_ref' => '14593']);
    MediaItem::factory()->game()->create(['provider_ref' => '115289']);
    $selection = new ImportSelection(['library', 'played']);

    runImportFile($user, 'gog-galaxy', putTransferFixture('gog-galaxy', 'gameDB.csv'), $selection);
    // Played again since: the last launch moved, which is not a second play.
    $later = (string) file_get_contents(base_path('tests/Fixtures/transfer/gog-galaxy/gameDB.csv'));
    Storage::disk('local')->put('imports/later.csv', str_replace('2024-03-09 23:02:13', '2024-06-01 10:00:00', $later));
    $again = runImportFile($user, 'gog-galaxy', 'imports/later.csv', $selection);

    expect($again->summary)->toContain('ratings: 0', 'list items: 0')
        ->and($user->plays()->count())->toBe(2);
});

test('a file without a title column is not a GOG Galaxy library', function () {
    $manifest = app(ImportSourceRegistry::class)->get('gog-galaxy')->analyze(ImportInput::file(base_path('tests/Fixtures/transfer/playnite/library-en.csv')));

    expect($manifest->valid)->toBeFalse()
        ->and($manifest->error)->toBe('The file is not a GOG Galaxy library from GOG-Galaxy-Export-Script: it has no title column.');
});
