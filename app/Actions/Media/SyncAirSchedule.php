<?php

namespace App\Actions\Media;

use App\Catalog\AirSchedule;
use App\Catalog\Hierarchy;
use App\Catalog\MediaKind;
use App\Events\Media\EpisodesRetimed;
use App\Models\MediaItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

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
    public function __construct(private AirSchedule $schedule, private Hierarchy $hierarchy) {}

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
        $episodes = MediaItem::query()
            ->whereIn('id', $this->hierarchy->treeIdsQuery([$show->id]))
            ->where('type', MediaKind::Episode->value)
            ->with('parent')
            ->get();

        $retimed = DB::transaction(function () use ($episodes, $times): bool {
            $retimed = false;

            foreach ($episodes as $episode) {
                $season = $episode->parent === null ? null : Hierarchy::seasonNumber($episode->parent);
                $key = "{$season}:{$episode->number}";

                if (! array_key_exists($key, $times)) {
                    continue;
                }

                $instant = AirSchedule::slotOn($times[$key], $episode->release_date?->toDateString());

                // Skip no-op writes so untouched episodes keep their timestamps.
                if ($instant === null ? $episode->release_time === null : $episode->release_time?->equalTo($instant)) {
                    continue;
                }

                $episode->update(['release_time' => $instant]);
                $retimed = true;
            }

            return $retimed;
        });

        if ($retimed) {
            Event::dispatch(new EpisodesRetimed($show->id));
        }
    }
}
