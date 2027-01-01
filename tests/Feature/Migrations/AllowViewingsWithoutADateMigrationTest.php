<?php

use App\Models\MediaItem;
use App\Models\Play;
use App\Models\UndoneDrop;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function allowViewingsWithoutADate(): Migration
{
    /** @var Migration $migration */
    $migration = require database_path('migrations/2027_01_01_000001_allow_viewings_without_a_date.php');

    return $migration;
}

/** @return list<string> */
function indexesOfPlays(): array
{
    return array_column(Schema::connection('scratch')->getIndexes('plays'), 'name');
}

/*
 * SQLite rebuilds a table to change a column, which must not take along the
 * rows that hang off it.
 */
test('the history and everything that hangs off it survive the change, both ways', function () {
    $connection = DB::getDefaultConnection();
    migratedScratchDatabase('undated');
    DB::setDefaultConnection('scratch');

    try {
        $play = Play::factory()->create(['watched_at' => '2026-02-01 20:00:00']);
        $issue = MediaItem::factory()->create(['type' => 'issue']);
        DB::table('undated_issue_reads')->insert(['user_id' => $play->user_id, 'media_item_id' => $issue->id, 'play_id' => $play->id]);
        UndoneDrop::query()->create(['user_id' => $play->user_id, 'media_item_id' => $play->media_item_id, 'dropped_at' => '2026-01-01 20:00:00', 'undone_at' => '2026-01-02 20:00:00']);
        $indexes = indexesOfPlays();

        allowViewingsWithoutADate()->down();
        expect(fn () => Play::factory()->create(['watched_at' => null]))->toThrow(QueryException::class);
        allowViewingsWithoutADate()->up();

        expect(Play::query()->sole()->watched_at?->toDateTimeString())->toBe('2026-02-01 20:00:00')
            ->and(DB::table('undated_issue_reads')->value('play_id'))->toBe($play->id)
            ->and(UndoneDrop::query()->sole()->dropped_at?->toDateTimeString())->toBe('2026-01-01 20:00:00')
            ->and(indexesOfPlays())->toEqualCanonicalizing($indexes)
            ->and(DB::select('pragma foreign_key_check'))->toBe([]);

        Play::factory()->create(['watched_at' => null]);

        expect(Play::query()->whereNull('watched_at')->count())->toBe(1);
    } finally {
        DB::setDefaultConnection($connection);
    }
});

test('going back is refused while an entry has no date', function (Closure $undated) {
    $undated();
    projectEveryLibrary();

    expect(fn () => allowViewingsWithoutADate()->down())->toThrow(RuntimeException::class, 'have no date');
})->with([
    'a viewing' => [fn () => Play::factory()->create(['watched_at' => null])],
    'a drop taken back' => [fn () => UndoneDrop::query()->create([
        'user_id' => User::factory()->create()->id,
        'media_item_id' => MediaItem::factory()->movie()->create()->id,
        'dropped_at' => null,
        'undone_at' => now(),
    ])],
]);
