<?php

namespace App\Support\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\File;

/**
 * The SQLite database's backups, in one directory beside it: the snapshot a
 * start takes before it migrates.
 */
final readonly class Backups
{
    /** Snapshots taken before migrating that are kept; older ones go. */
    public const KEPT_BEFORE_MIGRATING = 5;

    /**
     * Names the snapshot of an upgrade that has not finished. A start whose
     * migration fails is started again and again by the container's restart
     * policy; a snapshot on every round would copy a half-migrated database
     * and, a few rounds later, rotate the one taken before the upgrade out.
     */
    private const UNFINISHED_UPGRADE = 'unfinished-upgrade';

    public function __construct(private string $directory) {}

    /** The backups of the database in this file, in a directory beside it, on the same volume. */
    public static function beside(string $database): self
    {
        return new self(dirname($database).'/backups');
    }

    /** The snapshot an earlier start took before an upgrade that has not finished; none when every upgrade did. */
    public function unfinishedUpgrade(): ?string
    {
        $marker = $this->path(self::UNFINISHED_UPGRADE);

        if (! File::isFile($marker)) {
            return null;
        }

        $snapshot = $this->path(trim(File::get($marker)));

        return File::isFile($snapshot) ? $snapshot : null;
    }

    /**
     * A consistent snapshot of the database before its migrations run, kept as
     * the restore point until the upgrade finishes. `VACUUM INTO` reads the
     * database as one transaction, so a write in the log beside it is in or
     * out whole.
     *
     * @param  ?string  $version  the version that ran on the database last, which can run the snapshot again
     */
    public function snapshotBeforeMigrating(Connection $database, ?string $version): string
    {
        File::ensureDirectoryExists($this->directory);

        $label = $version === null ? '' : preg_replace('/[^A-Za-z0-9.-]+/', '-', $version).'-';
        $snapshot = $this->path('pre-migrate-'.$label.now()->format('Ymd-His').'.sqlite');

        $database->statement('VACUUM INTO ?', [$snapshot]);
        File::put($this->path(self::UNFINISHED_UPGRADE), basename($snapshot));
        $this->pruneSnapshots();

        return $snapshot;
    }

    /** The upgrade went through: the next one takes a snapshot of its own. */
    public function upgradeFinished(): void
    {
        File::delete($this->path(self::UNFINISHED_UPGRADE));
    }

    private function pruneSnapshots(): void
    {
        $snapshots = glob($this->path('pre-migrate-*.sqlite')) ?: [];
        usort($snapshots, fn (string $a, string $b): int => [filemtime($b), $b] <=> [filemtime($a), $a]);

        // An old snapshot that stays costs disk space, not data: the start goes on.
        File::delete(array_slice($snapshots, self::KEPT_BEFORE_MIGRATING));
    }

    private function path(string $name): string
    {
        return $this->directory.'/'.$name;
    }
}
