<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Data\ArchivedTitle;
use App\Library\Data\UserMediaState;
use Illuminate\Http\Request;

/** @mixin ArchivedTitle */
class ArchivedTitleResource extends ApiResource
{
    /** @param array<string, UserMediaState> $states */
    public function __construct(private readonly ArchivedTitle $entry, private readonly array $states)
    {
        parent::__construct($entry);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'media' => MediaSummaryResource::withState($this->entry->media, $this->states),
            'goneAt' => $this->entry->goneAt,
            'suggestedId' => $this->entry->suggestedId,
        ];
    }
}
