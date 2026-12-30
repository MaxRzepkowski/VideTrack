<?php

namespace App\Users\Data;

use App\Catalog\Data\MediaSummary;
use App\Enums\MediaUserStatus;
use App\Library\Data\EpisodePointer;
use App\Library\Data\PlayingEntry;
use App\Library\Data\UpNextEntry;
use App\Library\Data\UserMediaState;
use JsonSerializable;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One title on a profile's progress shelves. Only the owner's counters belong
 * here. The viewer's own buttons read the separate userStates map.
 */
#[TypeScript]
final readonly class ProgressEntry implements JsonSerializable
{
    public function __construct(
        public MediaSummary $media,
        public ?string $at,
        public MediaUserStatus $section,
        private ?UserMediaState $state,
        public ?UpNextEntry $upNext = null,
        private ?PlayingEntry $playing = null,
        private ?float $heldShare = null,
    ) {}

    /** A series counts unsettled aired parts before falling back to its counter. */
    public function remainingShare(): ?float
    {
        $aired = $this->state?->airedEpisodes;

        if ($aired !== null && $aired > 0) {
            return ($this->state->remainingEpisodes ?? 0) / $aired;
        }

        return $this->playing->remainingShare ?? $this->heldShare;
    }

    /**
     * @return array{
     *     id: null,
     *     at: string|null,
     *     media: MediaSummary,
     *     section: value-of<MediaUserStatus>,
     *     upNext?: UpNextEntry|null,
     *     watchedEpisodes?: int|null,
     *     airedEpisodes?: int|null,
     *     remainingEpisodes?: int|null,
     *     position?: int|null,
     *     nextEpisode?: EpisodePointer|null,
     *     skippedEpisodes?: int|null,
     *     remainingMinutes?: int|null,
     *     watchedMinutes?: int|null,
     *     progress?: int|null,
     *     remainingShare?: float|null
     * }
     */
    public function jsonSerialize(): array
    {
        $parts = $this->state === null ? [] : [
            'watchedEpisodes' => $this->state->watchedEpisodes,
            'airedEpisodes' => $this->state->airedEpisodes,
            'remainingEpisodes' => $this->state->remainingEpisodes,
            'position' => $this->state->position,
            'nextEpisode' => $this->state->nextEpisode,
            'skippedEpisodes' => $this->state->skippedEpisodes,
            'remainingMinutes' => $this->state->remainingMinutes,
            'watchedMinutes' => $this->state->watchedMinutes,
        ];

        return [
            'id' => null,
            'at' => $this->at,
            'media' => $this->media,
            'section' => $this->section->value,
            ...($this->playing === null
                ? ['upNext' => $this->upNext]
                : ['progress' => $this->playing->progress, 'remainingShare' => $this->playing->remainingShare]),
            ...$parts,
            ...($this->section === MediaUserStatus::OnHold
                ? ['progress' => $this->state?->progress, 'remainingShare' => $this->heldShare]
                : []),
        ];
    }
}
