<?php

namespace App\Tasks\Maintenance;

use App\Tasks\Data\TaskLine;
use App\Tasks\Maintenance\Data\CheckLine;
use App\Tasks\Maintenance\Health\HealthMetric;
use Carbon\CarbonImmutable;

/**
 * What a check tells about its run. Its lines are what it sees now, shown in
 * its row until the next run; the lines of the run before are at hand, so a
 * check can tell what changed. A note is something that happened and is
 * worth the task history (a change, a clean-up done); a run without notes
 * leaves no history behind. A measure is a number the weekly report reads
 * (the database's size, rows a clean-up removed); the runner keeps it.
 */
final class CheckReport
{
    /** @var list<CheckLine> */
    private array $lines = [];

    /** @var list<TaskLine> */
    private array $notes = [];

    /** @var array<string, int> by HealthMetric value */
    private array $measures = [];

    /**
     * @param  list<CheckLine>  $previous  what the run before said
     */
    public function __construct(
        private readonly array $previous = [],
        public readonly RunCause $cause = RunCause::Window,
        public readonly ?CarbonImmutable $startedAt = null,
    ) {}

    /** What the run before said about $subject, if it said anything. */
    public function previous(string $subject): ?CheckLine
    {
        foreach ($this->previous as $line) {
            if ($line->subject === $subject) {
                return $line;
            }
        }

        return null;
    }

    public function add(CheckLine $line): void
    {
        $this->lines[] = $line;
    }

    /**
     * @param  array<string, string|int>  $params
     */
    public function note(string $key, array $params = []): void
    {
        $this->notes[] = new TaskLine($key, $params);
    }

    public function measure(HealthMetric $metric, int $value): void
    {
        $this->measures[$metric->value] = $value;
    }

    /**
     * @return array<string, int> by HealthMetric value
     */
    public function measures(): array
    {
        return $this->measures;
    }

    /**
     * @return list<CheckLine>
     */
    public function lines(): array
    {
        return $this->lines;
    }

    /**
     * @return list<TaskLine>
     */
    public function notes(): array
    {
        return $this->notes;
    }
}
