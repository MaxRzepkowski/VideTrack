<?php

namespace App\Actions\Scrobble;

use App\Actions\Library\LogProgress;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\RateItem;
use App\Catalog\ProgressTotals;
use App\Catalog\ProgressUnit;
use App\Exceptions\IssueProgressConflict;
use App\Integrations\Scrobble\Data\ScrobbleEvent;
use App\Integrations\Scrobble\Data\ScrobbleOutcome;
use App\Integrations\Scrobble\DeliveryNote;
use App\Integrations\Scrobble\ScrobbleEventKind;
use App\Library\CatalogRuntime;
use App\Library\Data\ReportedPlayback;
use App\Library\Playback;
use App\Library\PlaybackCompletion;
use App\Library\PlaybackReports;
use App\Library\RatingScale;
use App\Library\ScrobbleDedup;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What a playback event means for one title, written through the ordinary
 * library actions: a finish is a play, a partial stop on a type that counts
 * its progress is a session, a rating is a rating, and an episode stopped in
 * its credits is a play once the next one starts. A media server reports a
 * stop, not a verdict, so whether it was watched is {@see PlaybackCompletion}'s
 * to say.
 */
final readonly class ApplyScrobbleEvent
{
    public function __construct(
        private ProgressTotals $totals,
        private MarkWatched $mark,
        private LogProgress $logProgress,
        private RateItem $rate,
        private ScrobbleDedup $dedup,
        private PlaybackReports $reports,
        private CatalogRuntime $runtime,
    ) {}

    public function execute(User $user, MediaItem $item, ScrobbleEvent $event): ScrobbleOutcome
    {
        // The intake dates every event it queues on arrival; an event nobody
        // dated is dated now, the closest moment still known.
        $occurredAt = $event->occurredAt ?? CarbonImmutable::now();

        if ($event->kind === ScrobbleEventKind::Rate) {
            // A source that reports ratings it does not want carried over
            // sends the event without one, so the log still shows the server
            // talking to us.
            if ($event->rating === null) {
                return ScrobbleOutcome::ignored(DeliveryNote::RatingNotImported);
            }

            if (! RatingScale::holds($event->rating)) {
                return ScrobbleOutcome::ignored(DeliveryNote::RatingOutOfRange);
            }

            $this->rate->execute($user, $item, $event->rating);

            return ScrobbleOutcome::accepted();
        }

        // A reader reports a position. Stopping near the end of a chapter
        // does not mean the reader has reached the credits of a film.
        $unit = $this->totals->unit($item);
        $playback = $unit?->isRead() ? null : $this->playbackOf($item, $event);

        // A volume report has no issue identities or dates. Keep its one
        // completion on the legacy counter, without fetching the issue list.
        if ($unit === ProgressUnit::Issues && $event->kind === ScrobbleEventKind::Complete) {
            $total = $this->totals->of($item);

            return $total === null
                ? ScrobbleOutcome::ignored(DeliveryNote::KindNotActionable)
                : $this->progress($user, $item, $total, $occurredAt);
        }

        if ($event->kind === ScrobbleEventKind::Complete || ($event->kind === ScrobbleEventKind::Stop && $playback !== null && PlaybackCompletion::finished($playback))) {
            // A late duplicate must not close a newer stop. Settle the
            // matching stop and its viewing in the same transaction.
            return DB::transaction(function () use ($user, $item, $occurredAt): ScrobbleOutcome {
                if ($this->dedup->alreadyPlayed($user, $item, $occurredAt)) {
                    return ScrobbleOutcome::ignored(DeliveryNote::AlreadyPlayed);
                }

                if ($this->dedup->superseded($user, $item, $occurredAt)) {
                    return ScrobbleOutcome::ignored(DeliveryNote::Superseded);
                }

                $this->reports->record($user, $item, ReportedPlayback::finished(null, $occurredAt));
                $this->mark->execute($user, $item, WatchedAt::at($occurredAt));

                return ScrobbleOutcome::accepted();
            });
        }

        $counted = $this->countFollowed($user, $item, $event, $playback, $occurredAt);

        // Below the threshold, but on a type that counts its own progress
        // (pages, minutes, chapters, issues), a partial stop is real
        // information — and a progress report is nothing else.
        if (in_array($event->kind, [ScrobbleEventKind::Stop, ScrobbleEventKind::Pause, ScrobbleEventKind::Progress], true)) {
            $position = $this->positionFrom($item, $event);

            if ($position !== null) {
                return $this->progress($user, $item, $position, $occurredAt);
            }

            if ($counted !== null) {
                return $counted;
            }

            // A film has no page to be on: the report was fine, the type
            // just has nowhere to keep it.
            if ($event->kind === ScrobbleEventKind::Progress && $unit === null) {
                return ScrobbleOutcome::ignored(DeliveryNote::NoProgressUnit);
            }

            return ScrobbleOutcome::ignored(DeliveryNote::BelowThreshold);
        }

        if ($counted !== null) {
            return $counted;
        }

        // A start, or an added title, means nothing more to the framework.
        // A source that wants it to say something says so in its own parse().
        return ScrobbleOutcome::ignored(DeliveryNote::KindNotActionable);
    }

    private function progress(User $user, MediaItem $item, int $position, CarbonImmutable $occurredAt): ScrobbleOutcome
    {
        return DB::transaction(function () use ($user, $item, $position, $occurredAt): ScrobbleOutcome {
            if ($this->dedup->supersededProgress($user, $item, $occurredAt)) {
                return ScrobbleOutcome::ignored(DeliveryNote::Superseded);
            }

            try {
                return $this->logProgress->execute($user, $item, null, $position, $occurredAt)
                    ? ScrobbleOutcome::accepted()
                    : ScrobbleOutcome::ignored(DeliveryNote::AlreadyPlayed);
            } catch (IssueProgressConflict) {
                // Individual readings take precedence even over a newer counter.
                return ScrobbleOutcome::ignored(DeliveryNote::Superseded);
            }
        });
    }

    /** How far a stop got, by the length the sender gives or else the catalog's; null for an event that says nothing of it. */
    private function playbackOf(MediaItem $item, ScrobbleEvent $event): ?Playback
    {
        return $event->progressPercent === null ? null : Playback::ofShare($event->progressPercent, $event->lengthSeconds ?? $this->runtime->seconds($item));
    }

    /**
     * The rule of the next episode ({@see PlaybackReports}): what this event
     * says of a playback, and the episodes stopped in their credits it makes
     * count, written as viewings at their stops. The note says which way it
     * came; null when none counted.
     */
    private function countFollowed(User $user, MediaItem $item, ScrobbleEvent $event, ?Playback $playback, CarbonImmutable $occurredAt): ?ScrobbleOutcome
    {
        $report = match (true) {
            $event->kind === ScrobbleEventKind::Stop && $playback !== null => ReportedPlayback::stoppedShort(null, $occurredAt, $playback, $occurredAt),
            in_array($event->kind, [ScrobbleEventKind::Start, ScrobbleEventKind::Pause, ScrobbleEventKind::Progress], true) => ReportedPlayback::playing($occurredAt),
            default => null,
        };

        if ($report === null) {
            return null;
        }

        // Together: a stop marked counted must not lose its viewing to a failure the retry cannot undo.
        return DB::transaction(function () use ($user, $item, $report): ?ScrobbleOutcome {
            $result = null;

            foreach ($this->reports->record($user, $item, $report)->counted as $stop) {
                if ($this->dedup->alreadyPlayed($user, $stop->episode, $stop->at)) {
                    continue;
                }

                if ($this->dedup->superseded($user, $stop->episode, $stop->at)) {
                    $result ??= ScrobbleOutcome::ignored(DeliveryNote::Superseded);

                    continue;
                }

                $this->mark->execute($user, $stop->episode, WatchedAt::at($stop->at));
                $result = ScrobbleOutcome::accepted($stop->episode->is($item) ? DeliveryNote::CountedAsTheNextEpisodeStarted : DeliveryNote::PreviousEpisodeCounted);
            }

            return $result;
        });
    }

    /**
     * Where the user is, in the type's own unit: the sender's count when it
     * gave one, else what its percentage means on a type with a maximum.
     * Null on a type without a unit, and when there is nothing to go on.
     */
    private function positionFrom(MediaItem $item, ScrobbleEvent $event): ?int
    {
        if ($this->totals->unit($item) === null) {
            return null;
        }

        if ($event->position !== null) {
            return $event->position;
        }

        if ($event->progressPercent === null) {
            return null;
        }

        $total = $this->totals->of($item);

        if ($total === null || $event->progressPercent >= 100) {
            return $total;
        }

        return min($total - 1, (int) round($total * $event->progressPercent / 100));
    }
}
