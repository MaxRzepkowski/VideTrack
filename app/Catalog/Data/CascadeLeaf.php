<?php

namespace App\Catalog\Data;

use App\Catalog\ItemMetadata;
use App\Models\MediaItem;
use App\Support\QueryRow;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use stdClass;

/**
 * A playable leaf a cascade from a container reaches (an episode of a show
 * or a season), read as a plain row: a long-running show has tens of
 * thousands of them, too many to hydrate as models.
 */
final readonly class CascadeLeaf
{
    /**
     * @param  list<int>  $path  the numbers from the container down to the leaf ([season, episode] under a show)
     */
    public function __construct(
        public int $id,
        public ?int $parentId,
        public string $type,
        public string $ref,
        public string $title,
        public ?int $number,
        public ?int $runtime,
        public bool $aired,
        public array $path,
        public ?string $issueNumber = null,
    ) {}

    /**
     * A container the descent starts from.
     *
     * @param  list<int>  $path
     */
    public static function fromItem(MediaItem $item, bool $aired, array $path): self
    {
        return new self(
            id: $item->id,
            parentId: $item->parent_id,
            type: $item->type,
            ref: $item->provider_ref,
            title: $item->title,
            number: $item->number,
            runtime: $item->runtime,
            issueNumber: ItemMetadata::issueNumber($item),
            aired: $aired,
            path: $path,
        );
    }

    /**
     * A child row as the descent selects it.
     *
     * @param  list<int>  $path
     */
    public static function fromRow(stdClass $row, bool $aired, array $path): self
    {
        return new self(
            id: QueryRow::int($row, 'id'),
            parentId: QueryRow::intOrNull($row, 'parent_id'),
            type: QueryRow::text($row, 'type'),
            ref: QueryRow::text($row, 'provider_ref'),
            title: QueryRow::text($row, 'title'),
            number: QueryRow::intOrNull($row, 'number'),
            runtime: QueryRow::intOrNull($row, 'runtime'),
            issueNumber: QueryRow::textOrNull($row, 'issue_number'),
            aired: $aired,
            path: $path,
        );
    }

    /**
     * An episode as its provider lists it, for a show without a stored tree:
     * no row stands behind it, so its ids name nothing.
     */
    public static function listed(MediaSummary $episode, CarbonInterface $today): self
    {
        return new self(
            id: 0,
            parentId: null,
            type: $episode->type,
            ref: $episode->ref,
            title: $episode->title,
            number: $episode->number,
            runtime: $episode->runtime,
            aired: MediaItem::airedBy($episode->releaseDate, $episode->releaseTime === null ? null : CarbonImmutable::parse($episode->releaseTime), $today),
            path: [$episode->seasonNumber ?? 0, $episode->number ?? 0],
        );
    }

    /**
     * The aired leaves a progression passes on its way to one of them; none
     * for a leaf it does not lead to (a special).
     *
     * @param  list<self>  $leaves  as a cascade reaches them, in hierarchy order
     * @return list<self>
     */
    public static function airedBefore(array $leaves, string $ref): array
    {
        $at = array_find($leaves, fn (self $leaf): bool => $leaf->ref === $ref);

        return $at === null ? [] : array_values(array_filter($leaves, fn (self $leaf): bool => $leaf->aired && self::compare($leaf, $at) < 0));
    }

    /** Hierarchy order: number by number from the top, a shorter path before the ones it starts. */
    public static function compare(self $a, self $b): int
    {
        foreach ($a->path as $level => $number) {
            if (! isset($b->path[$level])) {
                return 1;
            }

            if ($number !== $b->path[$level]) {
                return $number <=> $b->path[$level];
            }
        }

        return count($a->path) <=> count($b->path);
    }
}
