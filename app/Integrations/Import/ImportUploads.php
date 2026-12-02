<?php

namespace App\Integrations\Import;

use App\Enums\TaskRunStatus;
use App\Models\TaskRun;
use App\Support\Payload;
use App\Tasks\AbandonedRuns;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * The files of file imports, kept from the upload until their run reads
 * them. The run discards its file once it is over; a run whose job left the
 * queue without ending ({@see AbandonedRuns}) leaves its file behind, which
 * the nightly clean-up removes here.
 */
final readonly class ImportUploads
{
    private const DIRECTORY = 'imports';

    /** An upload is stored, then its run written, within one request: the file may be this much older than its run. */
    public const STASHED_BEFORE_RUN_SECONDS = 60;

    /** Keeps an uploaded file for its run; answers where it lies. */
    public function stash(UploadedFile $file): string
    {
        $stored = $file->store(self::DIRECTORY, 'local');

        if ($stored === false) {
            throw new RuntimeException('The uploaded file could not be stored.');
        }

        return Storage::disk('local')->path($stored);
    }

    /**
     * Removes the files older than the retention allows and than every open
     * import run: a run still waiting in the queue may be the one to read
     * any file stashed since it was queued, or the moment before, as its
     * file is stashed just before the run is written. Answers how many it
     * removed.
     */
    public function prune(): int
    {
        $directory = Storage::disk('local')->path(self::DIRECTORY);

        if (! File::isDirectory($directory)) {
            return 0;
        }

        $cutoff = now()->subHours(config()->integer('tracker.retention.import_uploads_hours'))->toImmutable();
        $oldestOpen = TaskRun::query()
            // Every source's run, by the one spelling of their names.
            ->where('name', 'like', ImportSourceRegistry::taskName('%'))
            ->whereIn('status', TaskRunStatus::open())
            ->oldest('queued_at')
            ->first();

        if ($oldestOpen !== null) {
            $cutoff = $cutoff->min($oldestOpen->queued_at->toImmutable()->subSeconds(self::STASHED_BEFORE_RUN_SECONDS));
        }

        $removed = 0;

        foreach (File::files($directory) as $file) {
            $stashed = Payload::epochSeconds($file->getMTime());

            if ($stashed instanceof CarbonImmutable && $stashed->lessThan($cutoff) && File::delete($file->getPathname())) {
                $removed++;
            }
        }

        return $removed;
    }
}
