<?php

namespace App\Tasks\Backups;

use Illuminate\Support\Facades\File;

/**
 * Where the scheduled backups go: a directory the operator names, on another
 * disk if they like, or beside the database. Readable by the instance's own
 * user alone, since every backup holds what the accounts keep.
 */
final readonly class BackupDirectory
{
    /** Every backup holds what the accounts keep: only the instance's own user opens the directories. */
    public const OWNER_ONLY = 0700;

    public function __construct(public string $path) {}

    /**
     * The configured directory; left unset, the one beside the database file,
     * or in the app's storage for a database that has no file.
     */
    public static function configured(?string $database): self
    {
        $chosen = config('tracker.backups.directory');

        if (is_string($chosen) && $chosen !== '') {
            return new self(rtrim($chosen, '/'));
        }

        return new self($database === null ? storage_path('app/backups') : dirname($database).'/backups');
    }

    /** The compressed copies of the whole database. */
    public function database(): BackupSeries
    {
        return new BackupSeries("{$this->path}/database", 'sqlite.gz');
    }

    /**
     * Makes the directory and its series' directories where missing, closed
     * to everyone but the instance's user; one the operator made keeps the
     * access they gave it. Answers whether the backups can be written there:
     * a directory the instance may not make or write to is the admin's to fix.
     */
    public function prepare(): bool
    {
        foreach ([$this->path, $this->database()->directory] as $directory) {
            if (! is_dir($directory)) {
                if (! self::canMake($directory)) {
                    return false;
                }

                File::makeDirectory($directory, self::OWNER_ONLY, recursive: true);
            }

            if (! is_writable($directory)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the backups lie on the same disk as $file: a disk that fails
     * takes both. None when the system will not say.
     */
    public function sharesDiskWith(string $file): ?bool
    {
        $backups = is_dir($this->path) ? stat($this->path) : false;
        $other = file_exists($file) ? stat($file) : false;

        return $backups === false || $other === false ? null : $backups['dev'] === $other['dev'];
    }

    /** Whether the nearest directory that exists above $directory lets one be made in it. */
    private static function canMake(string $directory): bool
    {
        $above = dirname($directory);

        while (! file_exists($above) && dirname($above) !== $above) {
            $above = dirname($above);
        }

        return is_dir($above) && is_writable($above);
    }
}
