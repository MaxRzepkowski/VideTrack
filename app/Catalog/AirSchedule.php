<?php

namespace App\Catalog;

use App\Catalog\Contracts\SupportsAirSchedule;
use App\Models\MediaItem;
use App\Support\Payload;
use Carbon\CarbonImmutable;

/**
 * A show's broadcast times from the air schedule, with the schedule's id for
 * the show remembered on the show's metadata (a module key, kept across
 * provider refreshes) so the lookup runs once.
 */
final readonly class AirSchedule
{
    /**
     * How many days a slot's UTC day may stand from the episode's air date:
     * the broadcaster's zone moves it by at most one (21:00 in New York is
     * the next day in UTC, 01:00 in Tokyo the day before).
     */
    private const DAY_DRIFT = 1;

    public function __construct(private SupportsAirSchedule $schedule) {}

    /**
     * The schedule's slot for an episode, when it belongs to the episode's
     * air date. Schedules number seasons their own way (anime, daily shows),
     * so a slot found under the same season and number can be another
     * episode's; it then stays off this one. An episode without an air date
     * takes no slot.
     */
    public static function slotOn(?string $airstamp, ?string $releaseDate): ?CarbonImmutable
    {
        $instant = Payload::instant($airstamp);

        if ($instant === null || $releaseDate === null) {
            return null;
        }

        $day = $instant->utc();
        $airDate = substr($releaseDate, 0, 10);

        foreach (range(-self::DAY_DRIFT, self::DAY_DRIFT) as $offset) {
            if ($day->addDays($offset)->toDateString() === $airDate) {
                return $instant;
            }
        }

        return null;
    }

    /**
     * Asks the schedule, matching the show and remembering the match the
     * first time. Empty when the schedule does not know the show.
     *
     * @return array<string, string|null> season:number => ISO-8601 airstamp, null without a slot
     */
    public function fetch(MediaItem $show): array
    {
        $id = $this->rememberedId($show) ?? $this->rememberMatch($show);

        return $id === null ? [] : $this->schedule->airTimes($id);
    }

    /**
     * What is already cached, never a live request. Null when nothing is.
     *
     * @return array<string, string|null>|null season:number => ISO-8601 airstamp, null without a slot
     */
    public function cached(MediaItem $show): ?array
    {
        $id = $this->rememberedId($show);

        return $id === null ? null : $this->schedule->cachedAirTimes($id);
    }

    private function rememberedId(MediaItem $show): ?int
    {
        $id = ItemMetadata::fromStored($show->metadata)->module($this->schedule->showIdKey());

        return is_int($id) && $id > 0 ? $id : null;
    }

    private function rememberMatch(MediaItem $show): ?int
    {
        $id = $this->schedule->findShow($show);

        if ($id !== null) {
            $show->update(['metadata' => ItemMetadata::fromStored($show->metadata)->withModule($this->schedule->showIdKey(), $id)->toStored()]);
        }

        return $id;
    }
}
