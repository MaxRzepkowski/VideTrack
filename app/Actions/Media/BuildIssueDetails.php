<?php

namespace App\Actions\Media;

use App\Catalog\Contracts\SupportsIssues;
use App\Catalog\Data\IssueCredits;
use App\Catalog\MediaKind;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderRegistry;
use App\Library\Data\PlayingEntry;
use App\Library\LibraryStates;
use App\Models\User;

final readonly class BuildIssueDetails
{
    public function __construct(
        private MediaTypeRegistry $types,
        private ProviderRegistry $providers,
        private ResolveTitleDetails $resolve,
        private ResolveStoredIssues $stored,
        private LibraryStates $states,
        private ResolveNowPlaying $playing,
    ) {}

    /** @return array<string, mixed>|null */
    public function execute(User $viewer, string $ref, string $issue, string $locale, bool $justRefreshed = false): ?array
    {
        if (! $this->types->hasIssues(MediaKind::Comic->value)) {
            return null;
        }
        $series = $this->types->get(MediaKind::Comic->value);
        $provider = $this->providers->forType($series);
        if (! $provider instanceof SupportsIssues || $series->childType === null || ! $this->types->has($series->childType)) {
            return null;
        }

        // The issue lookup already checks its volume. On failure use the same
        // local snapshot for the parent and neighbours without retrying it.
        $title = $this->resolve->execute($viewer, $series->childType, $ref.':'.$issue, $locale);
        if ($title->fromLibrary) {
            $stored = $this->stored->execute($series->code, $ref);
            if ($stored === null) {
                return null;
            }

            $comic = $stored->comic;
            $index = $stored->index;
        } else {
            $comic = $this->resolve->execute($viewer, $series->code, $ref, $locale)->details->summary;
            $index = $provider->datedIndex($ref);
        }

        $position = array_search($issue, array_column($index, 'id'), true);
        $credits = $title->details->extra['credits'] ?? null;

        $reading = fn (): ?PlayingEntry => once(fn () => $this->playing->execute($viewer, $comic)[0] ?? null);

        return [
            'readingEntry' => $reading,
            'comic' => $comic,
            'issue' => $title->details,
            'characterPortraits' => fn (): array => ! $title->fromLibrary && $credits instanceof IssueCredits
                ? $provider->characterPortraits($credits->characters, $justRefreshed)
                : [],
            'fromLibrary' => $title->fromLibrary,
            'removedAtSource' => $title->removedAtSource,
            'userStates' => fn (): array => $this->states->forIssues($viewer, $comic, [$comic, $title->details->summary], $index, $reading()),
            'previous' => $position === false ? null : ($index[$position - 1] ?? null),
            'next' => $position === false ? null : ($index[$position + 1] ?? null),
        ];
    }
}
