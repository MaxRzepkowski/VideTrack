<?php

use App\Jobs\RefreshCollections;
use App\Models\TaskRun;
use App\Support\Database\DataVolume;
use App\Support\Database\SqliteFile;
use App\Support\DiskSpace;
use App\Tasks\Data\TaskLine;
use App\Tasks\Maintenance\CheckLevel;
use App\Tasks\Maintenance\CheckReport;
use App\Tasks\Maintenance\Checks\SqliteUpkeep;
use App\Tasks\Maintenance\Data\CheckLine;
use App\Tasks\Maintenance\Health\HealthMetric;
use App\Tasks\Maintenance\SqliteUpkeepRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

// A database of its own, on a file in WAL mode like an instance's: the test database is in memory, where nothing is to compact.
beforeEach(function () {
    $this->path = scratchDirectory('volume').'/database.sqlite';
    touch($this->path);
    config(['database.connections.instance' => ['driver' => 'sqlite', 'database' => $this->path, 'journal_mode' => 'wal']]);
    config(['tracker.sqlite_upkeep.compact_from_megabytes' => 1]);
});

/** Rows of about $megabytes, then most of them gone: their pages stay in the file, unused. */
function fillAndEmpty(int $megabytes, float $emptied): void
{
    $database = DB::connection('instance');
    $database->statement('CREATE TABLE notes (body BLOB)');
    $database->statement('WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ?) INSERT INTO notes SELECT randomblob(1000) FROM n', [$megabytes * 1000]);
    $database->delete('DELETE FROM notes WHERE rowid % 100 < ?', [(int) ($emptied * 100)]);
    $database->select('PRAGMA wal_checkpoint(TRUNCATE)');
}

function upkeep(): CheckReport
{
    $report = new CheckReport;
    $file = SqliteFile::of(DB::connection('instance'));
    (new SqliteUpkeep($file, DataVolume::of($file), new DiskSpace))->run($report);

    return $report;
}

function stateOf(CheckReport $report, SqliteUpkeepRow $row): ?CheckLine
{
    return collect($report->lines())->firstWhere('subject', $row->value);
}

function said(?TaskLine $line): string
{
    return $line?->wording() ?? '';
}

test('a file mostly unused is written anew, and the history says how much it shrank', function () {
    fillAndEmpty(4, emptied: 0.75);
    $before = File::size($this->path);

    $report = upkeep();

    clearstatcache();
    expect($report->measures())->toBe([HealthMetric::DatabaseBytes->value => File::size($this->path)])
        ->and(File::size($this->path))->toBeLessThan($before / 2)
        ->and(said(stateOf($report, SqliteUpkeepRow::Compaction)?->state))->toBe('done')
        ->and(said(stateOf($report, SqliteUpkeepRow::File)?->state))->toMatch('/^\d+ MB, was 4 MB$/')
        ->and(said(stateOf($report, SqliteUpkeepRow::Unused)?->state))->toBe('0 MB, 0% of the file')
        ->and(said(stateOf($report, SqliteUpkeepRow::Statistics)?->state))->toBe('brought up to date')
        ->and($report->notes())->toHaveCount(1)
        ->and(said($report->notes()[0]))->toMatch('/^Compacted the database file from 4 MB to \d+ MB\.$/');
});

test('a file with little unused space is left as it is', function (float $emptied, int $fromMegabytes) {
    config(['tracker.sqlite_upkeep.compact_from_megabytes' => $fromMegabytes]);
    fillAndEmpty(4, $emptied);
    $before = File::size($this->path);

    $report = upkeep();

    clearstatcache();
    expect(File::size($this->path))->toBe($before)
        ->and(said(stateOf($report, SqliteUpkeepRow::Compaction)?->state))->toBe('not needed')
        ->and(said(stateOf($report, SqliteUpkeepRow::File)?->state))->toBe('4 MB')
        ->and($report->notes())->toBe([]);
})->with([
    'too small a part of the file' => [0.1, 1],
    'too few megabytes' => [0.75, 10],
]);

test('work waiting in the queue puts compacting off to next week', function () {
    fillAndEmpty(4, emptied: 0.75);
    config(['queue.default' => 'database']);
    dispatch(new RefreshCollections(TaskRun::queueTask('refresh-collections')));
    $before = File::size($this->path);

    $report = upkeep();

    clearstatcache();
    expect(File::size($this->path))->toBe($before)
        ->and(stateOf($report, SqliteUpkeepRow::Compaction)?->level)->toBe(CheckLevel::Ok)
        ->and(said(stateOf($report, SqliteUpkeepRow::Compaction)?->state))->toBe('put off to next week: work was waiting in the queue');
});

test('the write-ahead log is reported as it stands', function () {
    fillAndEmpty(1, emptied: 0);
    DB::connection('instance')->insert('INSERT INTO notes SELECT randomblob(1000) FROM notes');

    expect(said(stateOf(upkeep(), SqliteUpkeepRow::Log)?->state))->toMatch('/^[1-9]\d* MB$/');
});

test('a database in memory or of another engine has no file to look after', function () {
    expect(app(SqliteUpkeep::class)->applies())->toBeFalse()
        ->and((new SqliteUpkeep(SqliteFile::of(DB::connection('instance')), new DataVolume(storage_path()), new DiskSpace))->applies())->toBeTrue();
});
