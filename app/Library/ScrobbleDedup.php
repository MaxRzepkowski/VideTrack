<?php

namespace App\Library;

use App\Accounts\UserCalendar;
use App\Catalog\Hierarchy;
use App\Enums\PlayOutcome;
use App\Library\Data\HeldViewing;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Support\StoredTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether a viewing reported from outside is one the library already holds:
 * two servers watching the same player, a webhook and a later import of the
 * same history, two trackers one app reports to — each lands at a slightly
 * different time. Per user, not per source: that is the whole point.
 *
 * A held entry is taken at its stamp, whatever dated it: a play placed on a
 * release date by hand or on a source's last activity can stand for a viewing near
 * that moment, which is rare and costs one entry, never a duplicate. An entry
 * dated by day alone ({@see PlayDatePrecision::Day}) stands for any moment of
 * that day on the user's calendar, and for the window past its midnight: a
 * server reports a film when it ends, a diary dates it by the evening it
 * began.
 */
final readonly class ScrobbleDedup
{
    public function __construct(private MutationContext $mutations, private Hierarchy $hierarchy) {}

    /** How far apart, either way, two reports of one viewing may land. */
    public static function windowHours(): int
    {
        return config()->integer('tracker.scrobble.dedup_window_hours');
    }

    /**
     * A media server's report against every finished viewing in the window,
     * its own too: one server tells one viewing more than once (a stop, then
     * "watched").
     */
    public function alreadyPlayed(User $user, MediaItem $item, CarbonImmutable $at): bool
    {
        return $this->finishedAround($user, $item, $at, PlayDatePrecision::Exact)->exists();
    }

    /** A late finish must not resume a newer drop or clear an open attempt, even on the episode's show. */
    public function superseded(User $user, MediaItem $item, CarbonImmutable $at): bool
    {
        $ids = array_map(fn (MediaItem $node): int => $node->id, $this->hierarchy->ancestry($item));

        return $this->hasNewerState($user, $ids, $at)
            || $user->plays()->whereIn('media_item_id', $ids)
                ->where('watched_at', '>', $at)
                ->where('outcome', PlayOutcome::Dropped->value)
                ->exists();
    }

    /** A later finish also closes the counter, even outside the duplicate window. */
    public function supersededProgress(User $user, MediaItem $item, CarbonImmutable $at): bool
    {
        return $this->hasNewerState($user, [$item->id], $at)
            || Play::query()->historyOf($user, $item)->where('watched_at', '>', $at)->exists();
    }

    /** @param  list<int>  $ids */
    private function hasNewerState(User $user, array $ids, CarbonImmutable $at): bool
    {
        return $user->mediaStates()->whereIn('media_item_id', $ids)->where('updated_at', '>', $at)->exists();
    }

    /**
     * The viewing the library already holds for an imported one, null
     * when it holds none, weighed as the kind of record it comes from says
     * ({@see RecordKind}). Only a finished viewing stands for another. A
     * viewing held at the entry's very moment is the same entry met again,
     * whoever wrote it (Present); held only a little apart, the entry is a
     * duplicate of another record's (Duplicate).
     *
     * A history is weighed against the viewings any other source holds in
     * the window, a click or a history whose source was never kept included.
     * The source's own entries hours apart are two viewings: its history
     * lists each one. Only a viewing dated to when it happened is weighed; a
     * date that is the source's last activity, or none, says nothing about
     * the moment. A playback log is weighed against every finished viewing
     * in the window, as a media server's report is.
     */
    public function held(User $user, MediaItem $item, ?CarbonImmutable $at, PlayDating $dating, PlayDatePrecision $precision, PlayOutcome $outcome, RecordKind $record): ?HeldViewing
    {
        $weighed = $outcome === PlayOutcome::Completed && $at !== null && match ($record) {
            RecordKind::History => $dating === PlayDating::Viewing,
            RecordKind::PlaybackLog => true,
            RecordKind::Backup => false,
        };

        if (! $weighed) {
            return null;
        }

        $at = $precision->stamp($at);

        $around = $this->finishedAround($user, $item, $at, $precision)->get(['id', 'media_item_id', 'watched_at', 'source']);
        $atTheMoment = fn (Play $play): bool => $play->watched_at !== null && BackfillRules::isStampOf($play->watched_at, $at);
        $apart = $record === RecordKind::PlaybackLog
            ? $around->first()
            // The very moment is the same entry again: the import's own write
            // knows it, and fills in what it lacked.
            : $around->reject($atTheMoment)->first(fn (Play $play): bool => $play->source !== $this->mutations->current()->value());

        if ($apart === null) {
            return null;
        }

        $same = $around->first($atTheMoment);

        return $same === null ? new HeldViewing($apart, BackfillOutcome::Duplicate) : new HeldViewing($same, BackfillOutcome::Present);
    }

    /**
     * The finished viewings that may be the one reported at $at: a moment
     * within the window either way of it, and a day whose span holds it. A
     * report of a day alone spans that day too.
     *
     * @return Builder<Play>
     */
    private function finishedAround(User $user, MediaItem $item, CarbonImmutable $at, PlayDatePrecision $precision): Builder
    {
        $hours = self::windowHours();
        $calendar = UserCalendar::of($user);

        if ($precision === PlayDatePrecision::Day) {
            $day = $precision->stamp($at)->toDateString();
            $moments = [StoredTime::of($calendar->startOf($day)), StoredTime::of($calendar->endOf($day)->addHours($hours))];
            $days = [$day, $day];
        } else {
            $moments = [$at->subHours($hours), $at->addHours($hours)];
            $days = [$calendar->day($at->subHours($hours)), $calendar->day($at)];
        }

        return Play::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $item->id)
            ->where('outcome', PlayOutcome::Completed->value)
            ->where(fn (Builder $plays) => $plays
                ->where(fn (Builder $exact) => $exact
                    ->where('date_precision', PlayDatePrecision::Exact->value)
                    ->whereBetween('watched_at', $moments))
                ->orWhere(fn (Builder $dated) => $dated
                    ->where('date_precision', PlayDatePrecision::Day->value)
                    ->where('watched_at', '>=', $days[0])
                    ->where('watched_at', '<', CarbonImmutable::parse($days[1])->addDay()->toDateString())));
    }
}
