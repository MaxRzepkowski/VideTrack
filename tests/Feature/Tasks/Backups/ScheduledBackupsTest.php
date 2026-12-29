<?php

use App\Catalog\Data\IssueEntry;
use App\Catalog\IssueCatalog;
use App\Integrations\VideTrack\Backup\BackupWriter;
use App\Library\LibraryStates;
use App\Library\MutationSource;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Models\WatchCycle;
use App\Support\Database\BackupManifest;
use App\Support\Database\SqliteFile;
use App\Support\DiskSpace;
use App\Tasks\Backups\AccountBackups;
use App\Tasks\Backups\BackupDirectory;
use App\Tasks\Backups\BackupRow;
use App\Tasks\Backups\Retention;
use App\Tasks\Maintenance\CheckLevel;
use App\Tasks\Maintenance\CheckReport;
use App\Tasks\Maintenance\Checks\ScheduledBackups;
use App\Tasks\Maintenance\Data\CheckLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeDiskSpace;

// A database of its own, on a file in WAL mode like an instance's: the test database is in memory, where nothing is to copy.
beforeEach(function () {
    $this->volume = scratchDirectory('volume');
    $this->database = "{$this->volume}/database.sqlite";
    touch($this->database);
    config(['database.connections.instance' => ['driver' => 'sqlite', 'database' => $this->database, 'journal_mode' => 'wal']]);
    // Beside the database, as an instance keeps them unless the operator points them elsewhere.
    config(['tracker.backups.directory' => null]);
    DB::connection('instance')->statement('PRAGMA wal_autocheckpoint=0');
    copyTestSchema(DB::connection('instance'));
    DB::connection('instance')->statement('CREATE TABLE marks (mark TEXT)');
    DB::connection('instance')->insert("INSERT INTO marks (mark) VALUES ('tonight')");
    User::factory()->connection('instance')->count(2)->create();
    $this->series = BackupDirectory::configured($this->database)->database();
});

function backups(): ScheduledBackups
{
    $directory = BackupDirectory::configured(test()->database);

    return new ScheduledBackups(SqliteFile::of(DB::connection('instance')), $directory, Retention::configured(), new FakeDiskSpace, accountBackups());
}

function accountBackups(): AccountBackups
{
    return new AccountBackups(BackupDirectory::configured(test()->database), app(BackupWriter::class), Retention::configured());
}

function backUp(): CheckReport
{
    $report = new CheckReport;
    backups()->run($report);

    return $report;
}

function backupLine(CheckReport $report, BackupRow $row): CheckLine
{
    $line = collect($report->lines())->firstWhere('subject', $row->value);
    expect($line)->toBeInstanceOf(CheckLine::class);
    assert($line instanceof CheckLine);

    return $line;
}

/** What a compressed backup holds, unpacked into a database of its own. */
function markInBackup(string $backup): mixed
{
    $plain = scratchPath('unpacked.sqlite');
    File::put($plain, (string) file_get_contents("compress.zlib://{$backup}"));
    $mark = DB::connectUsing('unpacked', ['driver' => 'sqlite', 'database' => $plain], force: true)->scalar('SELECT mark FROM marks');
    DB::purge('unpacked');

    return $mark;
}

test('a nightly backup is a compressed copy of the database, with a manifest, that only the instance\'s user reads', function () {
    $report = backUp();

    $backup = array_key_first($this->series->all());
    $manifest = BackupManifest::of((string) $backup);

    expect($backup)->toBe("{$this->volume}/backups/database/videtrack-20261010-120000.sqlite.gz")
        ->and(markInBackup((string) $backup))->toBe('tonight')
        ->and(fileperms((string) $backup) & 0777)->toBe(0600)
        ->and(fileperms("{$this->volume}/backups/database") & 0777)->toBe(0700)
        ->and($manifest?->matches((string) $backup))->toBeTrue()
        ->and($manifest?->accounts)->toBe(2)
        ->and($manifest?->lastMigration)->toBe(DB::connection('instance')->table('migrations')->max('migration'))
        ->and($manifest?->version)->toBe(config('tracker.version'))
        ->and(backupLine($report, BackupRow::Database)->level)->toBe(CheckLevel::Ok)
        ->and(backupLine($report, BackupRow::Last)->state?->moments)->toEqual(['time' => now()->toImmutable()])
        ->and(backupLine($report, BackupRow::Disk)->state?->wording())->toBe('the same as the database')
        ->and(glob("{$this->volume}/backups/database/*.part"))->toBe([]);
});

test('a restored nightly database exports the same issue identities, old attempts and cycles as the nightly account backup', function () {
    enableComicsModule();
    [$copy, $cycleId] = DB::usingConnection('instance', function () {
        $reader = User::query()->oldest('id')->firstOrFail();
        $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 3]]);
        app(IssueCatalog::class)->refresh($series, [
            new IssueEntry('93', '0', 'Opening', 0),
            new IssueEntry('77', '1', 'A new day', 1),
            new IssueEntry('200', '500', 'A later story', 2),
        ]);
        $ids = $series->children()->pluck('id', 'provider_ref');
        $root = ['user_id' => $reader->id, 'media_item_id' => $series->id];
        $play = [...$root, 'source' => MutationSource::ui()->value(), 'issues_mapped' => true];
        Play::factory()->dropped()->create([...$play, 'amount' => 1, 'watched_at' => '2025-01-01', 'prior_attempt' => true]);
        $completion = Play::factory()->create([...$play, 'amount' => 3, 'watched_at' => '2025-02-01', 'pending_issue_refs' => ['42:999']]);
        DB::table('undated_issue_reads')->insert(['user_id' => $reader->id, 'media_item_id' => $ids['42:77'], 'play_id' => $completion->id]);
        $cycle = WatchCycle::factory()->create([...$root, 'started_at' => '2025-03-01']);
        $next = ['user_id' => $reader->id, 'watch_cycle_id' => $cycle->id, 'source' => MutationSource::api()->value()];
        Play::factory()->dropped()->create([...$next, 'media_item_id' => $ids['42:93'], 'watched_at' => '2025-03-02']);
        Play::factory()->create([...$next, 'media_item_id' => $ids['42:200'], 'watched_at' => '2025-03-03']);
        projectLibrary($reader);
        $expected = backupOf($reader);
        expect(backupLine(backUp(), BackupRow::Database)->level)->toBe(CheckLevel::Ok);
        [$path] = accountBackups()->newest($reader);
        expect(json_decode((string) file_get_contents("compress.zlib://{$path}"), true, flags: JSON_THROW_ON_ERROR))->toBe($expected);

        // A later edit must disappear only from the copy restored from last night.
        $completion->update(['pending_issue_refs' => null]);
        $cycle->delete();

        return [$expected, $cycle->id];
    });

    $backup = array_key_first($this->series->all());
    $this->artisan('vide:backup:restore', ['backup' => $backup, '--database' => 'instance'])->assertSuccessful();

    DB::usingConnection('instance', function () use ($copy, $cycleId) {
        [$reader, $other] = User::query()->oldest('id')->get()->all();
        $series = MediaItem::query()->where('type', 'comic')->sole();
        $state = app(LibraryStates::class)->resolveItem($reader, $series);
        expect(DB::select('PRAGMA foreign_key_check'))->toBe([])
            ->and(WatchCycle::query()->sole()->id)->toBe($cycleId)
            ->and($state->cycle)->toBe(2)
            ->and($state->watchedEpisodes)->toBe(1)
            ->and($state->skippedEpisodes)->toBe(1)
            ->and($state->nextEpisode?->ref)->toBe('42:77')
            ->and(backupOf($reader))->toBe($copy)
            ->and(backupOf($other)['plays'])->toBe([]);
        Http::assertNothingSent();

        Http::fake(['*/volume/4050-42/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 42, 'count_of_issues' => 3,
            'issues' => [['id' => 93, 'issue_number' => '0'], ['id' => 77, 'issue_number' => '1'], ['id' => 200, 'issue_number' => '500']],
        ]])]);
        Storage::fake('local');
        Storage::disk('local')->put('imports/restored.json', json_encode(backupOf($reader), JSON_THROW_ON_ERROR));
        $run = runImportFile($other, 'videtrack', 'imports/restored.json');
        $imported = backupOf($other);
        expect($run->errors)->not->toBeEmpty()
            ->and($imported['cycles'])->toBe($copy['cycles'])
            ->and($imported['plays'])->toBe($copy['plays'])
            ->and($imported['plays'][0]['prior_attempt'])->toBeTrue()
            ->and($imported['plays'][1]['undated_issue_refs'])->toBe(['42:77'])
            ->and($imported['plays'][1]['pending_issue_refs'])->toBe(['42:999'])
            ->and(backupOf($reader))->toBe($copy);
        Http::assertSentCount(1);
    });
});

test('the oldest backups go only once a new one is written, and a night that cannot write one keeps them all', function () {
    config(['tracker.backups.keep_daily' => 7, 'tracker.backups.keep_weekly' => 4]);
    File::ensureDirectoryExists($this->series->directory);

    for ($night = 1; $night <= 20; $night++) {
        $path = $this->series->pathFor(now()->toImmutable()->subDays($night));
        File::put($path, 'an earlier night');
        File::put(BackupManifest::pathFor($path), '{}');
    }
    File::put("{$this->series->directory}/videtrack-20261009-030000.sqlite.gz.sqlite.part", 'a run cut off');
    File::put("{$this->series->directory}/notes.txt", 'the operator\'s own');

    FakeDiskSpace::$free = 0;
    $refused = backUp();

    expect(count($this->series->all()))->toBe(20)
        // Out of the way of the room the next night needs.
        ->and(glob("{$this->series->directory}/*.part"))->toBe([])
        ->and(backupLine($refused, BackupRow::Database)->level)->toBe(CheckLevel::Problem)
        ->and(backupLine($refused, BackupRow::Database)->line->wording())->toStartWith('The nightly backup was skipped: it needs');

    FakeDiskSpace::$free = null;
    backUp();

    // Tonight's and the six nights before it, and the newest of each of the last four weeks (Monday to Sunday).
    expect(array_map(fn ($at) => $at->toDateString(), array_values($this->series->all())))->toBe([
        '2026-10-10', '2026-10-09', '2026-10-08', '2026-10-07', '2026-10-06', '2026-10-05', '2026-10-04', '2026-09-27', '2026-09-20',
    ])
        ->and(File::exists(BackupManifest::pathFor($this->series->pathFor(now()->toImmutable()->subDays(9)))))->toBeFalse()
        ->and(File::exists(BackupManifest::pathFor($this->series->pathFor(now()->toImmutable()->subDays(1)))))->toBeTrue()
        ->and(File::exists("{$this->series->directory}/notes.txt"))->toBeTrue();
});

test('a backup older than the nights allow is a problem for the admin, as is none at all', function () {
    File::ensureDirectoryExists($this->series->directory);
    File::put($this->series->pathFor(now()->toImmutable()->subHours(config()->integer('tracker.backups.overdue_after_hours') + 1)), 'old');
    FakeDiskSpace::$free = 0;

    expect(backupLine(backUp(), BackupRow::Last)->level)->toBe(CheckLevel::Problem);

    File::cleanDirectory($this->series->directory);

    expect(backupLine(backUp(), BackupRow::Last)->line->wording())->toBe('No backup has been made yet.');
});

test('the backups go where the operator points them', function () {
    $elsewhere = scratchDirectory('another-disk');
    config(['tracker.backups.directory' => $elsewhere]);

    backUp();

    expect(glob("{$elsewhere}/database/videtrack-*.sqlite.gz"))->toHaveCount(1)
        ->and(File::exists("{$this->volume}/backups"))->toBeFalse();
});

test('the backups apply only while switched on, and only to a SQLite database', function () {
    $check = fn (?SqliteFile $database) => new ScheduledBackups($database, BackupDirectory::configured($this->database), Retention::configured(), new DiskSpace, accountBackups());

    expect($check(SqliteFile::of(DB::connection('instance')))->applies())->toBeTrue()
        ->and($check(null)->applies())->toBeFalse();

    config(['tracker.backups.enabled' => false]);

    expect($check(SqliteFile::of(DB::connection('instance')))->applies())->toBeFalse();
});

test('a directory the instance cannot make is a problem for the admin, and nothing is copied', function () {
    File::put("{$this->volume}/a-file", 'in the way');
    config(['tracker.backups.directory' => "{$this->volume}/a-file/backups"]);

    $report = backUp();

    expect(backupLine($report, BackupRow::Directory)->level)->toBe(CheckLevel::Problem)
        ->and(backupLine($report, BackupRow::Directory)->line->wording())->toBe("The instance cannot write the backups to {$this->volume}/a-file/backups.")
        ->and(backupLine($report, BackupRow::Last)->level)->toBe(CheckLevel::Problem)
        ->and(collect($report->lines())->pluck('subject')->all())->toBe([BackupRow::Directory->value, BackupRow::Last->value]);
});

test('the real disk is asked for its room', function () {
    expect((new DiskSpace)->free($this->volume))->toBeGreaterThan(0)
        ->and((new DiskSpace)->free("{$this->volume}/nowhere"))->toBeNull();
});

test('each account gets a backup of its own, in a directory named by its id and when it was made', function () {
    $alex = User::factory()->create(['username' => 'alex', 'created_at' => '2026-01-02 10:00:00']);
    Play::factory()->create(['user_id' => $alex->id]);
    User::factory()->create(['username' => 'sam']);
    projectEveryLibrary();

    $report = backUp();

    $backup = accountBackups()->newest($alex)[0] ?? null;
    $file = json_decode((string) file_get_contents("compress.zlib://{$backup}"), true);

    expect($backup)->toBe("{$this->volume}/backups/accounts/{$alex->id}-20260102-100000/videtrack-20261010-120000.json.gz")
        ->and(fileperms((string) $backup) & 0777)->toBe(0600)
        ->and(fileperms(dirname((string) $backup)) & 0777)->toBe(0700)
        ->and($file['username'])->toBe('alex')
        ->and($file['plays'])->toHaveCount(1)
        ->and(backupLine($report, BackupRow::Accounts)->state?->wording())->toBe('2 backed up');
});

test('an account\'s backups keep to the same nights as the database\'s', function () {
    config(['tracker.backups.keep_daily' => 2, 'tracker.backups.keep_weekly' => 0]);
    $alex = User::factory()->create();

    foreach ([2, 1, 0] as $night) {
        accountBackups()->write($alex, now()->toImmutable()->subDays($night));
    }

    expect(accountBackups()->newestMadeAt($alex)?->toDateString())->toBe('2026-10-10')
        ->and(glob(dirname(accountBackups()->newest($alex)[0] ?? '').'/videtrack-*'))->toHaveCount(2);
});

test('an id a restored database hands out again opens none of the backups of the account that had it', function () {
    $alex = User::factory()->create(['created_at' => '2026-01-02 10:00:00']);
    accountBackups()->write($alex, now()->toImmutable());

    $newcomer = User::factory()->make(['id' => $alex->id, 'created_at' => '2026-10-10 11:00:00']);

    expect(accountBackups()->newest($newcomer))->toBeNull();
});

test('a night without room for the accounts\' backups writes none and tells the admin', function () {
    $alex = User::factory()->create();
    accountBackups()->write($alex, now()->toImmutable()->subDay());
    FakeDiskSpace::$free = 0;

    $line = backupLine(backUp(), BackupRow::Accounts);

    expect($line->level)->toBe(CheckLevel::Problem)
        ->and($line->line->wording())->toStartWith('The nightly backups of the accounts were skipped')
        ->and(accountBackups()->newestMadeAt($alex)?->toDateString())->toBe('2026-10-09');
});

test('a night whose copy cannot be written tells the admin, and the accounts are still backed up', function (string $blocked) {
    $alex = User::factory()->create();
    // A directory under the name of the unfinished file: SQLite or PHP cannot write there, whoever runs the test.
    File::ensureDirectoryExists($this->series->pathFor(now()->toImmutable()).$blocked);

    $report = backUp();
    $line = backupLine($report, BackupRow::Database);

    expect($line->level)->toBe(CheckLevel::Problem)
        ->and($line->line->key)->toBe('tasks.the_nightly_backup_failed')
        ->and(accountBackups()->newest($alex))->not->toBeNull();
})->with(['the copy' => '.sqlite.part', 'its compressed file' => '.part', 'its manifest' => '.manifest.json.part']);

test('an account whose backup breaks is told, and the accounts after it are still backed up', function () {
    $broken = User::factory()->create();
    // A title the file cannot hold: not text in any encoding the writer takes.
    $broken->lists()->create(['title' => "Mixtape \xB1"]);
    $next = User::factory()->create();

    $line = backupLine(backUp(), BackupRow::Accounts);

    expect($line->level)->toBe(CheckLevel::Problem)
        ->and($line->line->wording())->toBe('Accounts whose nightly backup failed: 1 of 2. The log says why.')
        ->and(accountBackups()->newest($broken))->toBeNull()
        ->and(accountBackups()->newest($next))->not->toBeNull()
        ->and(glob("{$this->volume}/backups/accounts/*/*.part"))->toBe([]);
});

test('the backups of an account that is gone stay as long as the retention would keep them, then go', function () {
    config(['tracker.backups.keep_daily' => 7, 'tracker.backups.keep_weekly' => 4]);
    $lately = User::factory()->create();
    accountBackups()->write($lately, now()->toImmutable()->subDays(3));
    $long = User::factory()->create(['created_at' => '2025-01-01 10:00:00']);
    accountBackups()->write($long, now()->toImmutable()->subWeeks(5));
    $here = User::factory()->create();
    accountBackups()->write($here, now()->toImmutable()->subWeeks(5));

    accountBackups()->forgetGone([$here]);

    expect(accountBackups()->newest($lately))->not->toBeNull()
        ->and(accountBackups()->newest($long))->toBeNull()
        ->and(accountBackups()->newest($here))->not->toBeNull();
});

test('the free space check includes database pages held only in the log', function () {
    $db = DB::connection('instance');
    $db->insert('INSERT INTO marks VALUES (randomblob(1048576))');
    FakeDiskSpace::$free = 65536;
    $usage = SqliteFile::of($db)->usage();

    $line = backupLine(backUp(), BackupRow::Database);

    expect($usage->fileBytes)->toBeLessThan(FakeDiskSpace::$free)
        ->and($usage->usedBytes())->toBeGreaterThan(1048576)
        ->and($line->level)->toBe(CheckLevel::Problem)
        ->and($line->line->key)->toBe('tasks.backup_skipped_no_disk')
        ->and($this->series->all())->toBe([]);
});
