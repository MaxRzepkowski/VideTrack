<?php

namespace App\Tracking;

use App\Catalog\Data\SubtreeNode;
use App\Catalog\DatePrecision;
use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeRegistry;
use App\Models\MediaItem;
use App\Notifications\Events\EpisodesMoved;
use App\Notifications\MediaEventPayload;
use App\Support\Payload;
use App\Tracking\Data\EpisodeMove;
use App\Tracking\Data\EpisodeWindow;
use Illuminate\Support\Facades\Cache;

/**
 * A show's coming episodes moved, or pulled from the schedule, by a refresh:
 * holiday breaks, sport and reshuffled schedules leave "an episode was due and
 * none came" without a word from the show's own date, which stays its first.
 * The caller takes the window before the refresh, asks for the changes after
 * it, then notes the episodes it found undated.
 *
 * A provider sometimes drops a date for a day, so an episode found without
 * one is only noted; it is told of as pulled when a refresh at least
 * {@see CONFIRM_AFTER_HOURS} later still finds it so. The note lives in the
 * cache, kept {@see NOTE_DAYS} days: an undated episode leaves the window, so
 * a note lost before a refresh confirms it loses that news, which is the
 * rarer and the less certain of the two.
 */
final readonly class EpisodeMoves
{
    /** How far ahead an episode's date is watched: a move is news in the weeks before the episode. */
    public const WINDOW_DAYS = 60;

    /** At most this many of a show's coming episodes are watched; a daily show would hold its whole season. */
    public const MAX_EPISODES = 30;

    /** How long an episode stays without a date before it reads as pulled: the next daily refresh, not a second look minutes later. */
    public const CONFIRM_AFTER_HOURS = 12;

    /** How long a note of an undated episode is kept for a refresh to confirm it. */
    private const NOTE_DAYS = 7;

    public function __construct(
        private MediaTypeRegistry $types,
        private Hierarchy $hierarchy,
    ) {}

    /**
     * The coming episodes known to the day, specials aside, and the ones
     * noted undated; null for a title that has no episodes. An episode known
     * only to its month has no day to move from.
     */
    public function window(MediaItem $root): ?EpisodeWindow
    {
        if ($this->types->get($root->type)->childType === null) {
            return null;
        }

        $today = today();
        $episodes = MediaItem::query()
            ->whereIn('id', $this->hierarchy->playableNodes($root)->map(fn (SubtreeNode $node): int => $node->id)->all())
            // Plain comparisons: the column is stored midnight-stamped.
            ->where('release_date', '>=', $today->toDateString())
            ->where('release_date', '<', $today->copy()->addDays(self::WINDOW_DAYS + 1)->toDateString())
            ->where('release_date_precision', DatePrecision::Day->value)
            ->orderBy('release_date')
            ->orderBy('id')
            ->limit(self::MAX_EPISODES)
            ->get(['id', 'release_date']);

        $days = [];

        foreach ($episodes as $episode) {
            if ($episode->release_date !== null) {
                $days[$episode->id] = $episode->release_date->toDateString();
            }
        }

        return new EpisodeWindow($days, $this->notes($root));
    }

    /**
     * What moved since `$before` was taken, as one event for the show: an
     * episode moved to another date still ahead (a date moved into the past
     * is the catalogue catching up, as with a title's own), one noted undated
     * earlier and still without a date, one noted earlier that came back on
     * another day. Null when nothing did.
     */
    public function changes(MediaItem $root, ?EpisodeWindow $before): ?MediaEventPayload
    {
        $moves = $before === null ? [] : $this->compare($before)['moves'];

        return $moves === [] ? null : EpisodesMoved::of($root, $moves);
    }

    /** Keeps the notes of the episodes the refresh found undated, for a later one to confirm. */
    public function noteUndated(MediaItem $root, ?EpisodeWindow $before): void
    {
        if ($before === null) {
            return;
        }

        $undated = $this->compare($before)['undated'];

        if ($undated === $before->undated) {
            return;
        }

        if ($undated === []) {
            Cache::forget($this->noteKey($root));

            return;
        }

        Cache::put($this->noteKey($root), $undated, now()->addDays(self::NOTE_DAYS));
    }

    /**
     * The episodes as they stand now against `$before`: the moves to tell of,
     * in season and episode order, and the undated ones still waiting.
     *
     * @return array{moves: list<EpisodeMove>, undated: array<int, array{date: string, seen: int}>}
     */
    private function compare(EpisodeWindow $before): array
    {
        $ids = array_keys($before->days + $before->undated);

        if ($ids === []) {
            return ['moves' => [], 'undated' => []];
        }

        $now = MediaItem::query()->with('parent')->whereIn('id', $ids)->get()->keyBy('id');
        $today = today()->toDateString();
        $confirmedBy = now()->subHours(self::CONFIRM_AFTER_HOURS)->getTimestamp();
        $moves = [];
        $undated = [];

        foreach ($before->undated as $id => $note) {
            $episode = $now->get($id);

            if ($episode === null || isset($before->days[$id])) {
                continue;
            }

            $date = $episode->release_date?->toDateString();

            if ($date === null) {
                if ($note['seen'] <= $confirmedBy) {
                    $moves[] = new EpisodeMove($episode, $note['date']);
                } else {
                    $undated[$id] = $note;
                }
            } elseif ($date !== $note['date'] && $episode->release_date_precision->isStillAhead($date, $today)) {
                $moves[] = new EpisodeMove($episode, $note['date']);
            }
        }

        foreach ($before->days as $id => $old) {
            $episode = $now->get($id);

            if ($episode === null) {
                continue;
            }

            $date = $episode->release_date?->toDateString();

            if ($date === null) {
                $undated[$id] = ['date' => $old, 'seen' => now()->getTimestamp()];
            } elseif ($date !== $old && $episode->release_date_precision->isStillAhead($date, $today)) {
                $moves[] = new EpisodeMove($episode, $old);
            }
        }

        usort($moves, fn (EpisodeMove $a, EpisodeMove $b): int => [$a->episode->parent?->number, $a->episode->number] <=> [$b->episode->parent?->number, $b->episode->number]);

        return ['moves' => $moves, 'undated' => $undated];
    }

    /**
     * The episodes noted undated, by row id.
     *
     * @return array<int, array{date: string, seen: int}>
     */
    private function notes(MediaItem $root): array
    {
        $notes = [];

        foreach (Payload::map(Cache::get($this->noteKey($root))) as $id => $note) {
            $note = Payload::map($note);
            $date = Payload::string($note, 'date');
            $seen = Payload::int($note, 'seen');

            if (is_int($id) && $date !== null && $seen !== null) {
                $notes[$id] = ['date' => $date, 'seen' => $seen];
            }
        }

        return $notes;
    }

    private function noteKey(MediaItem $root): string
    {
        return "episode-moves:undated:{$root->id}";
    }
}
