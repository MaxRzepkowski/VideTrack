<?php

use App\Models\MediaItem;
use App\Models\Rating;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * The in-memory test database has one connection and no WAL, so locking is
 * tried on a database file shared with a second connection, the way the
 * queue, the scheduler and the web server share the instance's file.
 */

/**
 * Writes the user's backup on a database file while a second connection,
 * which will not wait for a lock, rates the movie as soon as the backup has
 * read its first row.
 *
 * @return array{backup: array<string, mixed>, writerFailure: ?string, ratingsInDatabase: int}
 */
function backupWhileAnotherConnectionWrites(): array
{
    migratedScratchDatabase('backup-lock');
    config(['database.connections.writer' => [...config()->array('database.connections.scratch'), 'busy_timeout' => 0]]);

    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('scratch');

    try {
        $user = User::factory()->create();
        $movie = MediaItem::factory()->movie()->create();

        $writerFailure = null;
        $wrote = false;
        DB::listen(function (QueryExecuted $query) use ($user, $movie, &$writerFailure, &$wrote): void {
            if ($wrote || $query->connectionName !== 'scratch' || ! str_starts_with(strtolower($query->sql), 'select')) {
                return;
            }

            $wrote = true;

            try {
                Rating::factory()->connection('writer')->for($user)->for($movie, 'mediaItem')->create();
            } catch (QueryException $e) {
                $writerFailure = $e->getMessage();
            }
        });

        $backup = backupOf($user);
        $ratingsInDatabase = DB::table('ratings')->count();
    } finally {
        DB::setDefaultConnection($default);
    }

    return ['backup' => $backup, 'writerFailure' => $writerFailure, 'ratingsInDatabase' => $ratingsInDatabase];
}

test('a backup being written does not hold other writers back', function () {
    expect(backupWhileAnotherConnectionWrites()['writerFailure'])->toBeNull();
});

test('a backup keeps the picture it started with', function () {
    $run = backupWhileAnotherConnectionWrites();

    expect($run['ratingsInDatabase'])->toBe(1)
        ->and($run['backup']['ratings'])->toBe([]);
});
