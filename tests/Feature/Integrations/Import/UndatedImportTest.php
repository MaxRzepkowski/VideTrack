<?php

use App\Actions\Library\LogProgress;
use App\Actions\Library\UndoDrop;
use App\Enums\PlayOutcome;
use App\Integrations\Import\Data\ImportDrop;
use App\Integrations\Import\Data\ImportPlay;
use App\Integrations\Import\Data\ImportSelection;
use App\Integrations\Import\Rows\MediaRow;
use App\Library\LibraryStates;
use App\Library\PlayDatePrecision;
use App\Library\PlayDating;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
 * What a service gives no date for, or only the day it was ticked off, is
 * kept without a date: the day a book went on a shelf is not the day it was read.
 */

/**
 * The first title of a CSV fixture with these columns changed, put on the
 * fake local disk; its path there.
 *
 * @param  array<string, string>  $changes  column => value
 */
function putTransferCsv(string $source, string $name, array $changes): string
{
    $lines = array_map(str_getcsv(...), array_slice(explode("\n", (string) file_get_contents(base_path("tests/Fixtures/transfer/{$source}/{$name}"))), 0, 2));

    foreach ($changes as $column => $value) {
        $index = array_search($column, $lines[0], true);
        assert(is_int($index));
        $lines[1][$index] = $value;
    }

    $csv = implode("\n", array_map(fn (array $line): string => implode(',', array_map(fn (?string $cell): string => '"'.str_replace('"', '""', (string) $cell).'"', $line)), $lines));
    Storage::fake('local');
    Storage::disk('local')->put("imports/{$name}", $csv);

    return "imports/{$name}";
}

/** The book every book fixture opens with. */
function importedHobbit(): MediaItem
{
    enableBooksModule();
    fakeHardcover(['ByIsbn' => 'by_isbn', 'Search' => 'search']);

    return MediaItem::factory()->book()->create(['provider_ref' => '2459845']);
}

/** The game every game fixture opens with. */
function importedKnight(): MediaItem
{
    enableGamesModule();
    Http::fake(['*/games' => Http::response(jsonFixture('igdb/search'))]);

    return MediaItem::factory()->game()->create(['provider_ref' => '14593']);
}

test('an entry the service keeps no day for comes over without a date, once however often it is imported', function (string $source, string $file, string $category, array $changes, Closure $title, PlayOutcome $outcome) {
    $item = $title();
    $user = User::factory()->create();

    foreach ([1, 2] as $run) {
        runImportFile($user, $source, putTransferCsv($source, $file, $changes), new ImportSelection([$category]));

        $play = $user->plays()->where('media_item_id', $item->id)->where('outcome', $outcome->value)->orderBy('id')->first();

        expect($play?->watched_at)->toBeNull()
            ->and($play?->date_precision)->toBe(PlayDatePrecision::Exact)
            ->and($user->plays()->where('media_item_id', $item->id)->whereNull('watched_at')->count())->toBe(1);
    }
})->with([
    'Goodreads, read' => ['goodreads', 'library.csv', 'read', ['Date Read' => ''], importedHobbit(...), PlayOutcome::Completed],
    'Goodreads, did not finish' => ['goodreads', 'library.csv', 'did-not-finish', ['Date Read' => '', 'Exclusive Shelf' => 'did-not-finish', 'Bookshelves' => 'did-not-finish'], importedHobbit(...), PlayOutcome::Dropped],
    'StoryGraph, read' => ['storygraph', 'library.csv', 'read', ['Last Date Read' => '', 'Dates Read' => ''], importedHobbit(...), PlayOutcome::Completed],
    'StoryGraph, did not finish' => ['storygraph', 'library.csv', 'did-not-finish', ['Last Date Read' => '', 'Dates Read' => '', 'Read Status' => 'did-not-finish'], importedHobbit(...), PlayOutcome::Dropped],
    'BookWyrm, read' => ['bookwyrm', 'export.csv', 'read', ['finish_date' => ''], importedHobbit(...), PlayOutcome::Completed],
    'BookWyrm, stopped' => ['bookwyrm', 'export.csv', 'stopped-reading', ['finish_date' => '', 'shelf' => 'stopped-reading', 'shelf_name' => 'Stopped Reading'], importedHobbit(...), PlayOutcome::Dropped],
    'Grouvee, played' => ['grouvee', 'collection.csv', 'played', ['dates' => '[]'], importedKnight(...), PlayOutcome::Completed],
    'HowLongToBeat, completed' => ['hltb', 'games.csv', 'completed', ['Completion Date' => ''], importedKnight(...), PlayOutcome::Completed],
    'HowLongToBeat, retired' => ['hltb', 'games.csv', 'retired', ['Completion Date' => '', 'Completed' => '', 'Retired' => 'X'], importedKnight(...), PlayOutcome::Dropped],
]);

test('a game under way here is finished by a list that says so without a day', function () {
    enableGamesModule();
    $game = MediaItem::factory()->game()->create();
    $user = User::factory()->create();
    $this->travelTo('2026-01-05 12:00');
    app(LogProgress::class)->execute($user, $game, 120, null);
    $this->travelTo('2026-03-01 12:00');
    $row = fn (string $told): MediaRow => new MediaRow(subjectOf($game), plays: [new ImportPlay(CarbonImmutable::parse($told), dating: PlayDating::Listed)]);

    runFakeImport($user, [$row('2026-02-01 12:00')]);
    runFakeImport($user, [$row('2026-02-20 12:00')]);

    $state = app(LibraryStates::class)->resolveItem($user, $game);

    expect($user->plays()->sole()->watched_at)->toBeNull()
        ->and($user->plays()->sole()->amount)->toBe(120)
        ->and($user->mediaStates()->exists())->toBeFalse()
        ->and($state->watched)->toBeTrue()
        ->and($state->watchedAt)->toBeNull();
});

test('a game taken up again after the list was last told stays under way', function () {
    enableGamesModule();
    $game = MediaItem::factory()->game()->create();
    $user = User::factory()->create();
    $this->travelTo('2026-03-01 12:00');
    app(LogProgress::class)->execute($user, $game, 120, null);

    runFakeImport($user, [new MediaRow(subjectOf($game), plays: [new ImportPlay(CarbonImmutable::parse('2026-02-01 12:00'), dating: PlayDating::Listed)])]);

    expect($user->mediaStates()->exists())->toBeTrue()
        ->and($user->plays()->sole()->watched_at)->toBeNull();
});

test('a dated viewing of a title held without a date is added beside it', function () {
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create();

    runFakeImport($user, [new MediaRow(subjectOf($movie), plays: [new ImportPlay(null)])]);
    runFakeImport($user, [new MediaRow(subjectOf($movie), plays: [new ImportPlay(CarbonImmutable::parse('2026-02-01 20:00'))])]);

    expect($user->plays()->newestFirst()->get()->map(fn (Play $play): ?string => $play->watched_at?->toDateString())->all())->toBe(['2026-02-01', null]);
});

test('a file telling one title with a date and twice without brings three viewings, once, in any order', function (array $order) {
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create();
    $rows = array_map(fn (?string $at): MediaRow => new MediaRow(subjectOf($movie), plays: [new ImportPlay($at === null ? null : CarbonImmutable::parse($at))]), $order);

    runFakeImport($user, $rows);
    runFakeImport($user, $rows);

    expect($user->plays()->newestFirst()->get()->map(fn (Play $play): ?string => $play->watched_at?->toDateString())->all())->toBe(['2026-02-01', null, null]);
})->with([
    'the dated one first' => [['2026-02-01 20:00', null, null]],
    'the dated one between' => [[null, '2026-02-01 20:00', null]],
    'the dated one last' => [[null, null, '2026-02-01 20:00']],
]);

test('a viewing without a date is one beside the dated one its file shares with the library', function (string $heldAt, array $order) {
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create();
    Play::factory()->create(['user_id' => $user->id, 'media_item_id' => $movie->id, 'watched_at' => $heldAt, 'source' => 'ui']);
    projectLibrary($user);
    $rows = array_map(fn (?string $at): MediaRow => new MediaRow(subjectOf($movie), plays: [new ImportPlay($at === null ? null : CarbonImmutable::parse($at))]), $order);

    runFakeImport($user, $rows);
    runFakeImport($user, $rows);

    expect($user->plays()->newestFirst()->get()->map(fn (Play $play): ?string => $play->watched_at?->toDateTimeString())->all())->toBe([$heldAt, null]);
})->with([
    'the same moment' => ['2026-02-01 20:00:00'],
    'a click minutes apart' => ['2026-02-01 20:05:00'],
])->with([
    'the dated one first' => [['2026-02-01 20:00:00', null]],
    'the dated one last' => [[null, '2026-02-01 20:00:00']],
]);

test('a viewing without a date is the one another source dated', function () {
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create();
    Play::factory()->create(['user_id' => $user->id, 'media_item_id' => $movie->id, 'watched_at' => '2026-02-01 20:00:00']);
    projectLibrary($user);

    runFakeImport($user, [new MediaRow(subjectOf($movie), plays: [new ImportPlay(null)])]);

    expect($user->plays()->sole()->watched_at?->toDateString())->toBe('2026-02-01');
});

test('a drop taken back here comes back only once the list was told of another', function () {
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create();
    $row = fn (string $told): MediaRow => new MediaRow(subjectOf($movie), drop: new ImportDrop(CarbonImmutable::parse($told), dating: PlayDating::Listed));
    $this->travelTo('2026-02-10 12:00');
    runFakeImport($user, [$row('2026-02-01 12:00')]);

    expect($user->plays()->sole()->watched_at)->toBeNull();

    app(UndoDrop::class)->execute($user, $movie);
    runFakeImport($user, [$row('2026-02-01 12:00')]);
    expect($user->plays()->exists())->toBeFalse();

    runFakeImport($user, [$row('2026-02-20 12:00')]);
    runFakeImport($user, [$row('2026-02-20 12:00')]);
    expect($user->plays()->sole()->outcome)->toBe(PlayOutcome::Dropped);
});

test('a drop a list keeps no day for does not undo a later viewing here', function () {
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create();
    Play::factory()->create(['user_id' => $user->id, 'media_item_id' => $movie->id, 'watched_at' => '2026-03-01 20:00:00']);
    projectLibrary($user);

    runFakeImport($user, [new MediaRow(subjectOf($movie), drop: new ImportDrop(CarbonImmutable::parse('2026-02-01'), dating: PlayDating::Listed))]);

    expect($user->plays()->sole()->outcome)->toBe(PlayOutcome::Completed);
});
