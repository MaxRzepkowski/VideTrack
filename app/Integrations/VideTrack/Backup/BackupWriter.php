<?php

namespace App\Integrations\VideTrack\Backup;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Writes a user's whole library as a backup file, entry by entry, so the
 * download starts at once and a long history never sits in memory whole.
 * One entry per line keeps the file readable and diffable.
 */
final readonly class BackupWriter
{
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    private const SAVEPOINT = 'backup';

    public function __construct(private BackupEntries $entries) {}

    /**
     * Read in one transaction: the sections come out of one picture of the
     * library, so a play an import or a media server writes meanwhile cannot
     * shift the pages and show up twice or not at all.
     *
     * The transaction is opened by a savepoint because the connection begins
     * every other one IMMEDIATE, taking the write lock: outside a transaction
     * SQLite opens a savepoint as a deferred one, and on a WAL database a
     * deferred reader keeps its picture without that lock, so a scrobble or
     * a click in another tab is not held up while a long history is written
     * out. Inside a caller's transaction it nests and reads the caller's
     * picture. It only reads, so releasing it commits nothing.
     *
     * @param  resource  $out
     */
    public function write(User $user, $out): void
    {
        $connection = DB::connection();
        $connection->unprepared('SAVEPOINT '.self::SAVEPOINT);

        try {
            $this->entries($user, $out);
        } finally {
            // SQLite ends the transaction itself after a disk or I/O error;
            // releasing it again would bury that error under a second one.
            if ($connection->getPdo()->inTransaction()) {
                $connection->unprepared('RELEASE '.self::SAVEPOINT);
            }
        }
    }

    /**
     * @param  resource  $out
     */
    private function entries(User $user, $out): void
    {
        fwrite($out, '{'.$this->field('format', BackupFormat::NAME).','
            .$this->field('version', BackupFormat::VERSION).','
            .$this->field('exported_at', now()->toIso8601String()).','
            .$this->field('username', $user->username));

        foreach (BackupSection::cases() as $section) {
            fwrite($out, ",\n".json_encode($section->value, self::JSON).': [');
            $first = true;

            foreach ($this->entries->section($user, $section) as $entry) {
                fwrite($out, ($first ? "\n  " : ",\n  ").json_encode($entry->toArray(), self::JSON));
                $first = false;
            }

            fwrite($out, $first ? ']' : "\n]");
        }

        fwrite($out, "\n}\n");
    }

    private function field(string $key, string|int $value): string
    {
        return "\n".json_encode($key, self::JSON).': '.json_encode($value, self::JSON);
    }
}
