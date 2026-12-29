<?php

namespace App\Tracking\Surfaces;

use App\Accounts\Preferences\NotificationEvent;
use App\Actions\Media\SendMediaNotification;
use App\Catalog\IssueReleaseChecks;
use App\Catalog\MediaTypeRegistry;
use App\Enums\ReleaseKind;
use App\Models\NotificationMemory;
use App\Models\User;
use App\Notifications\Events\EpisodesReleased;
use App\Notifications\Events\HomeRelease;
use App\Notifications\Events\Released;
use App\Notifications\MediaEventPayload;
use App\Support\Payload;
use App\Tracking\Releases\ReleaseEntry;
use App\Tracking\Releases\ReleaseFeed;
use App\Tracking\Surface;
use Illuminate\Support\Collection;

/**
 * Today's releases of one user's tracked titles as notifications — aired
 * episodes, season premieres, title premieres, films leaving cinemas — from
 * the notifications column of the same matrix the calendar reads, so a ping
 * never surprises: whatever it announces was already visible on the calendar.
 * Dedup by payload key keeps catch-up re-runs from doubling a day, and a
 * show's episodes out on one day arrive as one notification listing them.
 */
final readonly class TodaysReleases
{
    /** @var list<string> */
    private array $issueTypes;

    public function __construct(
        private ReleaseFeed $feed,
        private SendMediaNotification $send,
        MediaTypeRegistry $types,
    ) {
        $this->issueTypes = array_values(array_filter($types->playableCodes(), $types->isIssue(...)));
    }

    /** @return array<int, list<string>> */
    public function pendingIssues(string $today): array
    {
        return IssueReleaseChecks::dueOn($today, $this->issueTypes);
    }

    /** Whether the user wants any of today's release pings at all. */
    public function wantedBy(User $user): bool
    {
        $preferences = $user->preferences;

        return $preferences->notifies(NotificationEvent::Episodes)
            || ($this->issueTypes !== [] && $preferences->notifies(NotificationEvent::Issues))
            || $preferences->notifies(NotificationEvent::Premieres)
            || $preferences->releaseMode(Surface::Notifications)->showsDigital();
    }

    /**
     * Sends the user today's release pings; answers how many were new.
     */
    public function announce(User $user, string $today): int
    {
        $created = 0;

        $entries = $this->feed
            ->entries($user, Surface::Notifications, $today, $today)
            // Per-platform game variants collapse — the event is about the
            // title, not the release row. (A film premiering and reaching VOD
            // on the same day arrives merged already, as one `both` entry;
            // this still guards the rest.)
            ->unique(fn (ReleaseEntry $entry) => $entry->media->type.':'.$entry->media->ref);

        // A show's episodes out together are one piece of news, said where
        // its first one comes.
        $episodes = $entries->filter(fn (ReleaseEntry $entry): bool => $entry->isPart() && ! $entry->isIssue());
        $episodesOf = $episodes->groupBy(fn (ReleaseEntry $entry): int => $entry->rootId);

        $said = $this->episodesSaid($user, $episodes, $today);

        foreach ($entries as $index => $entry) {
            $event = $episodes->has($index)
                ? $this->episodesEvent($episodesOf->pull($entry->rootId)?->reject(fn (ReleaseEntry $episode): bool => isset($said[Released::key($episode, $today)])), $today)
                : $this->titleEvent($entry, $user, $today);

            if ($event !== null && $event->wantedBy($user)) {
                $created += $this->send->execute($user, $event) ? 1 : 0;
            }
        }

        return $created;
    }

    /**
     * A title's own release. Home releases answer to the release mode alone,
     * which the feed already applied: a viewer who wants only those keeps
     * premieres switched off and still gets pinged, also when the film opens
     * in cinemas and at home on the same day.
     */
    private function titleEvent(ReleaseEntry $entry, User $user, string $today): MediaEventPayload
    {
        $event = Released::of($entry, $today);

        return ! $event->wantedBy($user) && $entry->media->releaseKind === ReleaseKind::Both
            ? HomeRelease::of($entry, $today)
            : $event;
    }

    /**
     * The episodes the user already heard about today, alone or among their
     * show's, so a second run the same day says only what is new. Read from
     * the notification memory: a notification the user deleted was still said.
     *
     * @param  Collection<int, ReleaseEntry>  $episodes
     * @return array<array-key, int> the keys of the ones said, flipped ({@see Released::key()})
     */
    private function episodesSaid(User $user, Collection $episodes, string $today): array
    {
        if ($episodes->isEmpty()) {
            return [];
        }

        return array_flip(Payload::strings(NotificationMemory::query()
            ->where('user_id', $user->id)
            ->whereIn('key', $episodes->map(fn (ReleaseEntry $episode): string => Released::key($episode, $today)))
            ->pluck('key')
            ->all()));
    }

    /**
     * The event for a show's episodes out today and not yet said, or null
     * when there are none (left, or once its show was taken).
     *
     * @param  Collection<int, ReleaseEntry>|null  $episodes
     */
    private function episodesEvent(?Collection $episodes, string $today): ?MediaEventPayload
    {
        if ($episodes === null || $episodes->isEmpty()) {
            return null;
        }

        if ($episodes->count() === 1) {
            return Released::of($episodes->sole(), $today);
        }

        return EpisodesReleased::several(
            array_values($episodes
                ->sort(fn (ReleaseEntry $a, ReleaseEntry $b): int => [$a->media->seasonNumber, $a->media->number] <=> [$b->media->seasonNumber, $b->media->number])
                ->all()),
            $today,
        );
    }
}
