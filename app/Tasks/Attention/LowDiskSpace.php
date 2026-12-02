<?php

namespace App\Tasks\Attention;

use App\Support\Bytes;
use App\Support\Database\DataVolume;
use App\Support\DiskSpace;
use App\Tasks\Attention\Contracts\AttentionSource;
use App\Tasks\Attention\Data\AttentionItem;
use App\Tasks\Attention\Data\PageVisit;
use App\Tasks\Data\TaskLine;
use App\Tasks\Data\WordedLine;
use App\Tasks\Maintenance\CheckLevel;

/**
 * Little room left on the disk the database lives on (the storage, for
 * another database engine): the night's copies and the database's own upkeep
 * stop first, then every write. Read when the page is opened, so it says how
 * things stand now.
 */
final readonly class LowDiskSpace implements AttentionSource
{
    public function __construct(
        private DataVolume $volume,
        private DiskSpace $disk,
    ) {}

    public function items(PageVisit $visit): array
    {
        $free = $this->disk->free($this->volume->path);

        if ($free === null || $free >= Bytes::fromMegabytes(config()->integer('tracker.low_disk_megabytes'))) {
            return [];
        }

        return [new AttentionItem(CheckLevel::Warning, __('tasks.the_disk_is_running_low'), [
            WordedLine::of(new TaskLine('tasks.only_size_is_free_at_path', ['size' => Bytes::megabytes($free), 'path' => $this->volume->path])),
            WordedLine::of(new TaskLine('tasks.backups_and_upkeep_stop_first')),
        ], null)];
    }
}
