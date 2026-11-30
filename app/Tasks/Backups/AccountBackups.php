<?php

namespace App\Tasks\Backups;

use App\Integrations\VideTrack\Backup\BackupWriter;
use App\Models\User;
use App\Support\Database\BackupFailed;
use App\Support\Database\Backups;
use App\Support\Database\SqliteFile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use LogicException;

/**
 * Each account's nightly backup: the same file the export page downloads,
 * compressed, in a directory of the account's own. The directory is named by
 * the account's id and the moment it was made, never by its name: a name
 * changes, and an id a restored database hands out again must not open
 * someone else's backups.
 */
final readonly class AccountBackups
{
    private const EXTENSION = 'json.gz';

    public function __construct(
        private BackupDirectory $directory,
        private BackupWriter $writer,
        private Retention $retention,
    ) {}

    /**
     * A backup of the account made now, written whole and read back before it
     * takes its name; the oldest go after it.
     *
     * @throws BackupFailed
     */
    public function write(User $user, CarbonImmutable $madeAt): void
    {
        $series = $this->series($user);
        File::ensureDirectoryExists($series->directory, BackupDirectory::OWNER_ONLY);
        $series->clearUnfinished();
        $backup = $series->pathFor($madeAt);
        $raw = "{$backup}.json.part";
        $packed = "{$backup}.part";

        try {
            $this->writeFile($user, $raw);
            Backups::compressChecked($raw, $packed);
            chmod($packed, SqliteFile::OWNER_ONLY);
            File::move($packed, $backup);
        } finally {
            File::delete([$raw, $packed]);
        }

        $series->prune($this->retention);
    }

    /**
     * The account's newest backup, by its path, with when it was made; none
     * before its first night.
     *
     * @return array{string, CarbonImmutable}|null
     */
    public function newest(User $user): ?array
    {
        $all = $this->series($user)->all();
        $path = array_key_first($all);

        return $path === null ? null : [$path, $all[$path]];
    }

    /** When the account's newest backup was made; never before its first night. */
    public function newestMadeAt(User $user): ?CarbonImmutable
    {
        return $this->series($user)->newestMadeAt();
    }

    /** The bytes the account's newest backup takes; none before its first night. */
    public function newestBytes(User $user): ?int
    {
        $newest = $this->newest($user);

        return $newest === null ? null : File::size($newest[0]);
    }

    /** Removes the account's backups: an account that goes takes its copies with it. */
    public function forget(User $user): void
    {
        File::deleteDirectory($this->series($user)->directory);
    }

    /**
     * Removes the backups of accounts that are no longer here, once they are
     * older than any backup the retention keeps. Not at once: after a restore
     * of an older database, they are all that is left of the accounts made
     * since, and the admin may still want them.
     *
     * @param  iterable<User>  $users  every account there is
     */
    public function forgetGone(iterable $users): void
    {
        $here = [];

        foreach ($users as $user) {
            $here[$this->series($user)->directory] = true;
        }

        $horizon = $this->retention->horizon(now()->toImmutable());

        foreach (glob("{$this->root()}/*", GLOB_ONLYDIR) ?: [] as $directory) {
            $newest = (new BackupSeries($directory, self::EXTENSION))->newestMadeAt();

            if (! isset($here[$directory]) && ($newest === null || $newest->lt($horizon))) {
                File::deleteDirectory($directory);
            }
        }
    }

    private function series(User $user): BackupSeries
    {
        $made = $user->created_at ?? throw new LogicException('An account without the moment it was made has no backups of its own.');

        return new BackupSeries("{$this->root()}/{$user->id}-{$made->format('Ymd-His')}", self::EXTENSION);
    }

    private function root(): string
    {
        return "{$this->directory->path}/accounts";
    }

    /** @throws BackupFailed */
    private function writeFile(User $user, string $path): void
    {
        $out = fopen($path, 'wb') ?: throw new BackupFailed('The backup of an account could not be opened for writing.');

        try {
            $this->writer->write($user, $out);
        } finally {
            fclose($out);
        }
    }
}
