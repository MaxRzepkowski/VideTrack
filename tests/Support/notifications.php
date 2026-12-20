<?php

use App\Catalog\Data\MediaSummary;
use App\Jobs\NotifyTodaysReleases;
use App\Models\TaskRun;
use App\Notifications\Events\Released;
use App\Notifications\MediaEventPayload;
use App\Tasks\TaskName;
use App\Tracking\Releases\ReleaseEntry;
use App\Tracking\Surfaces\TodaysReleases;

// Media events built the way the daily release task builds them.

function premiereEvent(string $title = 'Dune', string $ref = 'tmdb:1'): MediaEventPayload
{
    return Released::of(
        new ReleaseEntry(new MediaSummary(type: 'movie', ref: $ref, provider: 'tmdb', title: $title), rootId: 1, rootType: 'movie'),
        today()->toDateString(),
    );
}

/** The daily task telling every account of today's releases, run in place. */
function runNotifyReleases(): void
{
    (new NotifyTodaysReleases(TaskRun::queueTask(TaskName::NotifyReleases->value)))
        ->handle(app(TodaysReleases::class));
}
