<?php

namespace App\Actions\Media;

use App\Catalog\AirSchedule;
use App\Catalog\MediaKind;
use App\Models\MediaItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Backfills episode broadcast times from the air schedule onto the persisted
 * rows the calendar reads. Runs only from the background job, one show at a
 * time. An episode takes the schedule's slot only when it belongs to its air
 * date (`AirSchedule::slotOn`); a slot that does not, or that the schedule
 * took away, clears the time. Streaming premieres are left without a time,
 * and an episode the schedule does not list is not touched.
 */
final readonly class SyncAirSchedule
{
    public function __construct(private AirSchedule $schedule) {}

    public function execute(MediaItem $show): void
    {
        if ($show->type !== MediaKind::Show->value) {
            return;
        }

        $times = $this->schedule->fetch($show);

        if ($times !== []) {
            $this->applyTimes($show, $times);
        }
    }

    /**
     * @param  array<string, string|null>  $times  season:number => ISO airstamp, null without a slot
     */
    private function applyTimes(MediaItem $show, array $times): void
    {
        /** @var Collection<int, MediaItem> $seasons */
        $seasons = MediaItem::query()->where('parent_id', $show->id)->get();
        $seasonNumbers = $seasons->mapWithKeys(fn (MediaItem $season): array => [$season->id => $season->number]);

        $episodes = MediaItem::query()
            ->whereIn('parent_id', $seasons->pluck('id'))
            ->get();

        DB::transaction(function () use ($episodes, $seasonNumbers, $times) {
            foreach ($episodes as $episode) {
                $key = $seasonNumbers[$episode->parent_id].':'.$episode->number;

                if (! array_key_exists($key, $times)) {
                    continue;
                }

                $instant = AirSchedule::slotOn($times[$key], $episode->release_date?->toDateString());

                // Skip no-op writes so untouched episodes keep their timestamps.
                if ($instant === null ? $episode->release_time === null : $episode->release_time?->equalTo($instant)) {
                    continue;
                }

                $episode->update(['release_time' => $instant]);
            }
        });
    }
}
