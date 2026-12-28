<?php

namespace App\Library;

use App\Catalog\EpisodeOrder;
use App\Catalog\MediaTypeRegistry;
use App\Library\Data\CountedStop;
use App\Library\Data\RecordedPlayback;
use App\Library\Data\ReportedPlayback;
use App\Models\MediaItem;
use App\Models\PlaybackReport;
use App\Models\User;
use App\Support\QueryRow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The rule of the next episode: an episode stopped short of watched, far
 * enough in, counts once the next one is seen to start soon after, since
 * that is a player moving on in the credits. The two reports arrive apart
 * (two deliveries, two runs of an import, a file read newest first), so
 * each report is kept a short while and weighed against those before it,
 * either way round. The only reader and writer of `playback_reports`.
 *
 * What counts is said back, not written: the caller writes the viewing
 * the way its source writes any other.
 */
final readonly class PlaybackReports
{
    /** Long enough for an import's runs a quarter of an hour apart; a report only ever meets one minutes from it. */
    public const KEEP_HOURS = 48;

    public function __construct(private MediaTypeRegistry $types, private EpisodeOrder $order) {}

    public function record(User $user, MediaItem $item, ReportedPlayback $report): RecordedPlayback
    {
        if (! $this->isEpisode($item)) {
            return new RecordedPlayback;
        }

        return DB::transaction(function () use ($user, $item, $report): RecordedPlayback {
            PlaybackReport::query()->where('user_id', $user->id)->where('created_at', '<', now()->subHours(self::KEEP_HOURS))->delete();

            if ($report->state === PlaybackState::Finished && $report->finishedAt !== null) {
                // A late finish can arrive during a rewatch. Without a start,
                // only stops close enough to be the same viewing belong to it.
                $from = $report->began ?? $report->finishedAt->subHours(ScrobbleDedup::windowHours());
                $this->openStops($user)->where('media_item_id', $item->id)
                    ->whereBetween('stopped_at', [$from, $report->finishedAt])
                    ->update(['counted' => true]);
            }

            $neighbours = null;
            $counted = [];

            if ($report->began !== null && $this->openStops($user)->where('media_item_id', '!=', $item->id)->whereBetween('stopped_at', $this->around($report->began))->exists()) {
                $neighbours = $this->order->around($item);
                $previous = $neighbours['before'] === null ? null : $this->countStopBefore($user, $neighbours['before'], $report->began);

                if ($previous !== null) {
                    $counted[] = $previous;
                }
            }

            // Kept to count later only when it got far enough in for moving on to mean the credits.
            $stop = $report->stop !== null && PlaybackCompletion::countsIfNextFollows($report->stop->playback) ? $report->stop : null;

            if ($report->began === null && $stop === null) {
                return new RecordedPlayback($counted);
            }

            $row = PlaybackReport::query()->create([
                'user_id' => $user->id,
                'media_item_id' => $item->id,
                'began_at' => $report->began,
                'stopped_at' => $stop?->at,
                'counts_at' => $stop?->countsAt,
                'counted' => false,
                'created_at' => now(),
            ]);

            if ($stop === null) {
                return new RecordedPlayback($counted);
            }

            $neighbours ??= $this->order->around($item);

            if ($neighbours['after'] !== null && $this->startedNear($user, $neighbours['after'], $stop->at)) {
                $row->update(['counted' => true]);
                $counted[] = new CountedStop($item, $stop->countsAt);

                return new RecordedPlayback($counted);
            }

            return new RecordedPlayback($counted, $row->id);
        });
    }

    /** Every report of the user's, for a library wiped clean. */
    public function forget(User $user): void
    {
        PlaybackReport::query()->where('user_id', $user->id)->delete();
    }

    /** Whether the stop {@see record()} left open has counted since. */
    public function counted(int $stop): bool
    {
        return PlaybackReport::query()->whereKey($stop)->where('counted', true)->exists();
    }

    private function isEpisode(MediaItem $item): bool
    {
        $type = $this->types->get($item->type);

        return $type->playable && $type->parentType !== null && $type->progressUnit === null;
    }

    /**
     * The latest open stop of the episode before, near the moment the one
     * after it began; it and the earlier stops of that playback count.
     */
    private function countStopBefore(User $user, int $episodeId, CarbonImmutable $began): ?CountedStop
    {
        $stops = $this->openStops($user)->where('media_item_id', $episodeId)->whereBetween('stopped_at', $this->around($began));
        $latest = (clone $stops)->orderByDesc('stopped_at')->first();

        if ($latest === null) {
            return null;
        }

        $stops->update(['counted' => true]);

        // Every stop is kept with the moment its viewing carries.
        return new CountedStop(MediaItem::query()->findOrFail($episodeId), QueryRow::moment($latest, 'counts_at'));
    }

    private function startedNear(User $user, int $episodeId, CarbonImmutable $stoppedAt): bool
    {
        return PlaybackReport::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $episodeId)
            ->whereBetween('began_at', $this->around($stoppedAt))
            ->exists();
    }

    /** @return Builder<PlaybackReport> */
    private function openStops(User $user): Builder
    {
        return PlaybackReport::query()->where('user_id', $user->id)->where('counted', false)->whereNotNull('stopped_at');
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function around(CarbonImmutable $moment): array
    {
        $minutes = PlaybackCompletion::nextEpisodeMinutes();

        return [$moment->subMinutes($minutes), $moment->addMinutes($minutes)];
    }
}
