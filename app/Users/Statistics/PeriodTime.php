<?php

namespace App\Users\Statistics;

use App\Catalog\MediaTypeRegistry;
use App\Library\ReadingTime;
use App\Users\Statistics\Data\HistoryEntry;

/** Each root type has one unit. Round its reading estimate only after adding up the entire period. */
final readonly class PeriodTime
{
    /** @var array<string, int> minutes, pages, chapters or issues by root type */
    public array $amounts;

    /** @var array<string, int> minutes for types that are read */
    public array $estimates;

    /** @var array<string, int> logged and estimated minutes by root type */
    public array $minutes;

    /** @param list<HistoryEntry> $entries */
    public static function forEntries(array $entries, MediaTypeRegistry $types, ReadingTime $reading): self
    {
        $amounts = [];
        foreach ($entries as $entry) {
            $amounts[$entry->rootType] = ($amounts[$entry->rootType] ?? 0) + ($entry->cost->amount ?? 0);
        }

        return new self($amounts, $types, $reading);
    }

    /** @param array<string, int> $amounts */
    public function __construct(array $amounts, MediaTypeRegistry $types, ReadingTime $reading)
    {
        $estimates = [];
        foreach ($types->titleCodes() as $code) {
            $estimate = $reading->of($types->get($code)->progressUnit, $amounts[$code] ?? 0);
            if ($estimate !== null) {
                $estimates[$code] = $estimate;
            }
        }

        $this->amounts = $amounts;
        $this->estimates = $estimates;
        $this->minutes = array_filter($estimates + $amounts);
    }

    public function readingMinutes(): int
    {
        return array_sum($this->estimates);
    }

    public function loggedMinutes(): int
    {
        return array_sum($this->minutes) - $this->readingMinutes();
    }
}
