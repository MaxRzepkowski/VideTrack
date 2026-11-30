<?php

namespace App\Tasks\Backups;

use Carbon\CarbonImmutable;

/**
 * Which backups of a series stay: the newest of each of the last days and
 * the newest of each of the last weeks, so a mistake noticed late still has a
 * copy from before it, while the series stays a few dozen files at most.
 */
final readonly class Retention
{
    public function __construct(
        private int $daily,
        private int $weekly,
    ) {}

    public static function configured(): self
    {
        return new self(config()->integer('tracker.backups.keep_daily'), config()->integer('tracker.backups.keep_weekly'));
    }

    /**
     * How far back the kept backups reach at most: a backup older than this
     * would be gone by now from a series still made every night.
     */
    public function horizon(CarbonImmutable $now): CarbonImmutable
    {
        return $now->subWeeks(max($this->weekly, (int) ceil($this->daily / 7)));
    }

    /**
     * @param  array<string, CarbonImmutable>  $made  each backup by its name, with when it was made
     * @return list<string> the names that stay
     */
    public function kept(array $made): array
    {
        uasort($made, fn (CarbonImmutable $a, CarbonImmutable $b): int => $b <=> $a);
        $days = [];
        $weeks = [];
        $kept = [];

        foreach ($made as $name => $at) {
            $keep = false;
            $day = $at->format('Y-m-d');
            $week = $at->format('o-W');

            if (! isset($days[$day]) && count($days) < $this->daily) {
                $days[$day] = $keep = true;
            }

            if (! isset($weeks[$week]) && count($weeks) < $this->weekly) {
                $weeks[$week] = $keep = true;
            }

            if ($keep) {
                $kept[] = $name;
            }
        }

        return $kept;
    }
}
