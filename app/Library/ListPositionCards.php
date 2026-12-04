<?php

namespace App\Library;

use App\Catalog\Creators\CreatorKind;
use App\Catalog\Data\MediaSummary;
use App\Catalog\MediaItemSummaries;
use App\Catalog\MediaTypeRegistry;
use App\Models\ListItem;

/**
 * A list position as a card: a title in its hierarchy (an episode names its
 * show), a person or a company as a card of its own type, which the list page
 * renders as a portrait without an action bar.
 */
final readonly class ListPositionCards
{
    /** What a page of positions loads with them, so no card reaches for a relation one at a time. */
    public const RELATIONS = ['mediaItem.parent.parent', 'person', 'company'];

    public function __construct(
        private MediaItemSummaries $cards,
        private MediaTypeRegistry $types,
    ) {}

    /** Null for a position whose target is gone. */
    public function of(ListItem $item): ?MediaSummary
    {
        if ($item->person !== null) {
            return new MediaSummary(
                type: CreatorKind::PERSON_CARD,
                ref: $item->person->provider_ref,
                provider: $item->person->provider,
                title: $item->person->name,
                posterPath: $item->person->profile_path,
            );
        }

        if ($item->company !== null) {
            return new MediaSummary(
                type: CreatorKind::COMPANY_CARD,
                ref: $item->company->provider_ref,
                provider: $item->company->provider,
                title: $item->company->name,
                posterPath: $item->company->logo_path,
                creatorKind: CreatorKind::from($item->company->kind),
                makes: $this->types->rootServedBy($item->company->provider),
            );
        }

        return $item->mediaItem === null ? null : $this->cards->inContext($item->mediaItem);
    }
}
