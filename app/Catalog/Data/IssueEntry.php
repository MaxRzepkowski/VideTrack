<?php

namespace App\Catalog\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A printed number can be zero, have a suffix, or occur on two different editions. */
#[TypeScript]
final readonly class IssueEntry
{
    public const MAX_NUMBER_LENGTH = 100;

    public function __construct(
        public string $id,
        public string $number,
        public string $title,
        public int $offset,
        public ?string $releaseDate = null,
        public ?string $posterPath = null,
        public ?string $saleDate = null,
        public ?string $coverDate = null,
    ) {}

    public function withPublication(IssuePublication $card): self
    {
        return clone($this, [
            'releaseDate' => $card->releaseDate(),
            'posterPath' => $card->posterPath,
            'saleDate' => $card->saleDate,
            'coverDate' => $card->coverDate,
        ]);
    }

    /** @return array{issueNumber: string, saleDate: ?string, coverDate: ?string} */
    public function details(): array
    {
        return ['issueNumber' => $this->number, ...IssuePublication::of($this)->details()];
    }

    public static function numberedTitle(string $number): string
    {
        return '#'.$number;
    }

    public static function matchesNumber(string $printed, string $input): bool
    {
        return strcasecmp($printed, ltrim(trim($input), '#')) === 0;
    }
}
