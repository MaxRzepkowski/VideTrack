<?php

namespace App\Catalog\Data;

use App\Catalog\ItemMetadata;
use App\Models\MediaItem;
use App\Support\Payload;

/** Prefer the actual day of sale even when it came from the less detailed answer. */
final readonly class IssuePublication
{
    public function __construct(
        public ?string $saleDate,
        public ?string $coverDate,
        public ?string $posterPath,
    ) {}

    /** @param array<array-key, mixed> $row */
    public static function fromCache(array $row): self
    {
        return new self(
            Payload::calendarDate($row, 'saleDate'),
            Payload::calendarDate($row, 'coverDate'),
            Payload::webAddress($row, 'posterPath'),
        );
    }

    public static function of(IssueEntry|MediaSummary $entry): self
    {
        if ($entry instanceof IssueEntry) {
            return new self($entry->saleDate, $entry->coverDate ?? ($entry->saleDate === null ? $entry->releaseDate : null), $entry->posterPath);
        }

        return $entry->publication ?? new self(null, $entry->releaseDate, $entry->posterPath);
    }

    /** @return array{saleDate: ?string, coverDate: ?string} */
    public function details(): array
    {
        return ['saleDate' => $this->saleDate, 'coverDate' => $this->coverDate];
    }

    public function withFallback(?self $other): self
    {
        return new self(
            $this->saleDate ?? $other?->saleDate,
            $this->coverDate ?? $other?->coverDate,
            $this->posterPath ?? $other?->posterPath,
        );
    }

    public function releaseDate(?MediaItem $stored = null): ?string
    {
        $sale = $stored === null ? null : ItemMetadata::issuePublication($stored)->saleDate;

        return $this->saleDate ?? $sale ?? $this->coverDate ?? $stored?->release_date?->toDateString();
    }
}
