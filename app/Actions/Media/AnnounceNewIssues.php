<?php

namespace App\Actions\Media;

use App\Catalog\IssueReleaseChecks;
use App\Models\MediaItem;
use App\Notifications\Events\IssueReleased;
use App\Notifications\MediaEventPayload;
use App\Support\Numbers;
use App\Tasks\ScheduledTasks;
use App\Tasks\TaskName;
use App\Tracking\Releases\IssueReleases;
use App\Tracking\TrackedAudience;
use Illuminate\Support\Traits\Localizable;
use Throwable;

/**
 * The morning release run cannot see an issue first listed later in the day
 * or one without a sale or cover date. Both runs claim the same event key.
 */
final readonly class AnnounceNewIssues
{
    use Localizable {
        withLocale as private;
    }

    public function __construct(
        private TrackedAudience $audience,
        private SendMediaNotification $send,
    ) {}

    /** @param  list<string>  $added */
    public function execute(MediaItem $root, array $added): int
    {
        if ($added === []) {
            return 0;
        }
        $issues = $root->listedChildren()->whereIn('provider_ref', $added)->get();

        // Give today's scheduled releases their usual morning slot. Late
        // listings and undated issues cannot rely on that run.
        $today = today();
        $morningAhead = ScheduledTasks::find(TaskName::NotifyReleases)?->nextRunAt()->isSameDay($today);
        $released = $issues->filter(fn (MediaItem $issue): bool => $issue->hasAired($today)
            && ! ($morningAhead && $issue->release_date?->isSameDay($today)));
        if ($released->isEmpty()) {
            return 0;
        }

        $users = $this->audience->usersFor($root);
        $settled = IssueReleases::settled(Numbers::ints($users->pluck('id')->all()), Numbers::ints($released->modelKeys()));
        $failed = [];
        $sent = 0;
        foreach ($users as $user) {
            foreach ($released as $issue) {
                if (isset($settled[$user->id][$issue->id])) {
                    continue;
                }

                try {
                    $event = $this->withLocale($user->preferredLocale(),
                        fn (): MediaEventPayload => IssueReleased::of(IssueReleases::entry($issue, $root)));
                    if ($event->wantedBy($user) && $this->send->execute($user, $event)) {
                        $sent++;
                    }
                } catch (Throwable $e) {
                    $failed[$issue->provider_ref] = true;
                    report($e);
                }
            }
        }

        $confirmed = [];
        foreach ($released as $issue) {
            if (! isset($failed[$issue->provider_ref])) {
                $confirmed[] = $issue->provider_ref;
            }
        }
        if ($confirmed !== []) {
            IssueReleaseChecks::confirmed([$root->id => $confirmed]);
        }

        return $sent;
    }
}
