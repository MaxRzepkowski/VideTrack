<?php

namespace App\Tasks\Backups;

use App\Support\Database\BackupManifest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;

/**
 * One kind of scheduled backup in a directory of its own, one file per run
 * named by when it was made on the instance's clock, so the names sort in
 * time order. Files the series did not write are left alone.
 */
final readonly class BackupSeries
{
    private const PREFIX = 'videtrack-';

    private const STAMP = 'Ymd-His';

    /** A file a run is still writing, or one a run cut off left behind. */
    private const UNFINISHED = '.part';

    /**
     * @param  string  $extension  what follows the stamp in a backup's name (`sqlite.gz`)
     */
    public function __construct(
        public string $directory,
        private string $extension,
    ) {}

    /** Where a backup made at $at goes. */
    public function pathFor(CarbonImmutable $at): string
    {
        return "{$this->directory}/".self::PREFIX.$at->format(self::STAMP).".{$this->extension}";
    }

    /**
     * Every backup of the series, the newest first.
     *
     * @return array<string, CarbonImmutable> path => when it was made
     */
    public function all(): array
    {
        $made = [];
        $pattern = '/^'.preg_quote(self::PREFIX, '/').'(\d{8}-\d{6})\.'.preg_quote($this->extension, '/').'$/';

        foreach (glob("{$this->directory}/".self::PREFIX.'*') ?: [] as $path) {
            if (preg_match($pattern, basename($path), $match) === 1) {
                $at = CarbonImmutable::createFromFormat(self::STAMP, $match[1]);

                if ($at !== null) {
                    $made[$path] = $at;
                }
            }
        }

        uasort($made, fn (CarbonImmutable $a, CarbonImmutable $b): int => $b <=> $a);

        return $made;
    }

    /** When the newest backup was made; never before the first. */
    public function newestMadeAt(): ?CarbonImmutable
    {
        $all = $this->all();

        return $all === [] ? null : reset($all);
    }

    /** Removes the backups the retention lets go, each with its manifest. */
    public function prune(Retention $retention): void
    {
        $all = $this->all();

        foreach (array_diff(array_keys($all), $retention->kept($all)) as $path) {
            File::delete([$path, BackupManifest::pathFor($path)]);
        }
    }

    /**
     * Removes what a run cut off (its worker killed, the container stopped)
     * left half-written: a copy the size of the database, in the way of the
     * room the next one needs.
     */
    public function clearUnfinished(): void
    {
        File::delete(glob("{$this->directory}/*".self::UNFINISHED) ?: []);
    }
}
