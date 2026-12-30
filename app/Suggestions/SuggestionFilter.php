<?php

namespace App\Suggestions;

use App\Accounts\UserCalendar;
use App\Catalog\Data\MediaSummary;
use App\Catalog\DatePrecision;
use App\Catalog\StoredPositions;
use App\Models\LibraryEntry;
use App\Models\User;
use App\Suggestions\Data\TitleStandings;
use App\Support\QueryRow;

/**
 * The one rule for what a shelf may not put forward: a title not out yet, a
 * title the user has already finished, begun or dropped, and a title without
 * a poster ({@see TitleStandings::isSuggestible()}). Read from the
 * library projection, like every card's state. Whether a title is out is
 * judged by its stored row where there is one: the refresh keeps it fresh,
 * while a shelf's card is a copy from when its set was fetched.
 */
final readonly class SuggestionFilter
{
    public function __construct(private StoredPositions $stored) {}

    /** Titles whose standing is read in one query. */
    private const CHUNK = 500;

    /**
     * @param  list<MediaSummary>  $titles
     */
    public function standings(User $viewer, array $titles): TitleStandings
    {
        $refsByType = [];

        foreach ($titles as $title) {
            $refsByType[$title->type][] = $title->ref;
        }

        $finished = [];
        $touched = [];

        foreach ($refsByType as $type => $refs) {
            foreach (array_chunk(array_values(array_unique($refs)), self::CHUNK) as $chunk) {
                $entries = LibraryEntry::query()
                    ->ofRoots()
                    ->where('library_entries.user_id', $viewer->id)
                    ->join('media_items', 'media_items.id', '=', 'library_entries.media_item_id')
                    ->where('media_items.type', $type)
                    ->whereIn('media_items.provider_ref', $chunk)
                    ->toBase()
                    ->get([
                        'media_items.provider_ref',
                        'library_entries.watched',
                        'library_entries.played',
                        'library_entries.dropped_at',
                        'library_entries.status',
                    ]);

                foreach ($entries as $entry) {
                    $key = MediaSummary::keyOf($type, QueryRow::text($entry, 'provider_ref'));

                    if ((bool) $entry->watched) {
                        $finished[$key] = true;
                    } elseif (
                        (bool) $entry->played
                        || QueryRow::textOrNull($entry, 'dropped_at') !== null
                        || QueryRow::textOrNull($entry, 'status') !== null
                    ) {
                        $touched[$key] = true;
                    }
                }
            }
        }

        // Out by the viewer's own day, as their calendar and countdowns count it.
        return new TitleStandings($finished, $touched, UserCalendar::of($viewer)->today(), $this->storedDates($titles));
    }

    /**
     * The release date each title's stored row holds, with how much of it is
     * known, by card key; a title without a row is left out (its card's date
     * stands).
     *
     * @param  list<MediaSummary>  $titles
     * @return array<string, array{0: string|null, 1: DatePrecision}>
     */
    private function storedDates(array $titles): array
    {
        $dates = [];

        foreach ($this->stored->among(array_map(fn (MediaSummary $title): array => [$title->type, $title->ref], $titles)) as $key => $item) {
            $dates[$key] = [$item->release_date?->toDateString(), $item->release_date_precision];
        }

        return $dates;
    }
}
