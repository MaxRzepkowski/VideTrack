<?php

namespace App\Support\Database;

use App\Support\Payload;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;

/**
 * What a compressed backup of the database holds, in a small file beside it:
 * which build wrote it, up to which migration, when, for how many accounts,
 * and the backup's checksum, so a restore can tell a damaged copy before it
 * puts it in the database's place.
 */
final readonly class BackupManifest
{
    public const FORMAT = 'videtrack-database-backup';

    public function __construct(
        public string $version,
        public ?string $lastMigration,
        public CarbonImmutable $madeAt,
        public int $accounts,
        public string $sha256,
    ) {}

    /**
     * The manifest file of a backup: beside it, under the backup's whole name,
     * so the same backup unpacked by hand is not taken for the file it
     * describes.
     */
    public static function pathFor(string $backup): string
    {
        return "{$backup}.manifest.json";
    }

    /**
     * The manifest beside a backup; none for a backup without one (a copy
     * made by hand).
     *
     * @throws RestoreRefused when there is one that cannot be read
     */
    public static function of(string $backup): ?self
    {
        $path = self::pathFor($backup);

        if (! File::isFile($path)) {
            return null;
        }

        $data = json_decode(File::get($path), true);
        $read = is_array($data) && ($data['format'] ?? null) === self::FORMAT ? $data : [];
        $version = Payload::string($read, 'version');
        $madeAt = Payload::instant($read['made_at'] ?? null);
        $accounts = Payload::int($read, 'accounts');
        $sha256 = Payload::string($read, 'sha256');

        if ($version === null || $madeAt === null || $accounts === null || $sha256 === null) {
            throw new RestoreRefused('The backup\'s manifest cannot be read: it is damaged.');
        }

        return new self($version, Payload::string($read, 'last_migration'), $madeAt, $accounts, $sha256);
    }

    /** Whether the file is the one the manifest was written for. */
    public function matches(string $backup): bool
    {
        $sha256 = hash_file('sha256', $backup);

        return $sha256 !== false && hash_equals($this->sha256, $sha256);
    }

    /** @return array{format: string, version: string, last_migration: string|null, made_at: string, accounts: int, sha256: string} */
    public function toArray(): array
    {
        return [
            'format' => self::FORMAT,
            'version' => $this->version,
            'last_migration' => $this->lastMigration,
            'made_at' => $this->madeAt->toIso8601String(),
            'accounts' => $this->accounts,
            'sha256' => $this->sha256,
        ];
    }
}
