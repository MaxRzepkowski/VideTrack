<?php

namespace App\Tracking\Releases;

use App\Accounts\UserCalendar;
use App\Catalog\Data\MediaSummary;
use Carbon\CarbonImmutable;
use JsonSerializable;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One release of a tracked title: the card announcing it, and the title it
 * belongs to — an episode belongs to its show, a film or a game to itself.
 * The front calls it a calendar entry: `ReleaseEntry` there is a film's
 * dated release in one country.
 */
#[TypeScript(name: 'CalendarEntry')]
final readonly class ReleaseEntry implements JsonSerializable
{
    /** @param  list<string>  $platforms  individual names before presentation */
    public function __construct(
        public MediaSummary $media,
        /** The tracked title (hierarchy root) the release belongs to. */
        public int $rootId,
        public string $rootType,
        /** The series title, for an episode or issue. */
        public ?string $showTitle = null,
        /** The release's own row. A related game listed only in metadata has none. */
        public ?int $itemId = null,
        public array $platforms = [],
    ) {}

    /** A part of its title (an episode of a show), not the title itself. */
    public function isPart(): bool
    {
        return $this->media->type !== $this->rootType;
    }

    public function isIssue(): bool
    {
        return $this->media->issueNumber !== null;
    }

    /**
     * The episode opening a numbered season, as the provider marks it: a show
     * whose numbering runs on across seasons opens one past episode 1, and
     * specials premiere nothing.
     */
    public function opensSeason(): bool
    {
        return $this->isPart() && $this->media->episodeBadge?->isPremiere() === true;
    }

    /**
     * The day it comes out for the viewer: a broadcast slot's day on their
     * clock (21:00 on Monday in New York is Tuesday in Warsaw), otherwise the
     * release's own date. Every surface places a release on this day; a feed
     * item's identity stays on the release's own date.
     */
    public function dayFor(UserCalendar $calendar): ?string
    {
        $time = $this->media->releaseTime;

        return $time === null ? $this->media->releaseDate : $calendar->day(CarbonImmutable::parse($time));
    }

    /**
     * @return array{media: MediaSummary, showTitle: string|null}
     */
    public function jsonSerialize(): array
    {
        return ['media' => $this->media, 'showTitle' => $this->showTitle];
    }
}
