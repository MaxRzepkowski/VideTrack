<?php

namespace App\Catalog;

/**
 * Code-level definition of a media type. New media types are
 * added by registering another definition — the core never hardcodes types.
 */
final readonly class MediaTypeDefinition
{
    public function __construct(
        public string $code,
        public string $provider,
        /** Type code of the parent in the hierarchy (season → show), null for roots. */
        public ?string $parentType = null,
        /** Type code of the children in the hierarchy (show → season), null for leaves. */
        public ?string $childType = null,
        /** Whether a play can be logged directly on this type (movie, episode). */
        public bool $playable = false,
        /** Whether the type appears as a standalone result in search/discover. */
        public bool $searchable = false,
        /**
         * Child number excluded from root-level cascades and derived status
         * (season 0 / Specials for shows); null = no specials
         * semantics. Explicit interaction with the special child still works.
         */
        public ?int $specialsChildNumber = null,
        /**
         * Whether the user can put a dropped / on-hold status on this type
         * (roots only: shows, games — not one-shot movies).
         */
        public bool $userStatus = false,
        /**
         * Unit of user-recorded progress for continuously consumed flat
         * types (Minutes for games, Pages for books); null = progress is
         * either derived (shows) or does not apply (movies). Types with a
         * unit get session logging, the manual in-progress status and the
         * progress editor.
         */
        public ?ProgressUnit $progressUnit = null,
        /**
         * Translation key naming a group of titles of this type ("TV shows"),
         * for text that sorts titles by type — the daily digest's sections.
         * Parts of a hierarchy go under their root and need none.
         */
        public ?string $pluralLabel = null,
        /** The emoji heading that group in plain-text channels. */
        public ?string $emoji = null,
        /**
         * The type's palette colour (`--color-media-*` in app.css) for
         * channels that cannot read the stylesheet — a Discord embed. Parts
         * of a hierarchy take their root's.
         */
        public ?string $color = null,
        /** The provider can identify a part independently of its position. */
        public bool $hasSourceId = false,
    ) {}

    /** What a group of titles of this type is called; a type that names none goes by its code. */
    public function groupName(?string $locale = null): string
    {
        return $this->pluralLabel === null ? $this->code : __($this->pluralLabel, [], $locale);
    }

    public function isRoot(): bool
    {
        return $this->parentType === null;
    }

    /** A series with a printed number for each child and a count for the whole title. */
    public function hasIssues(): bool
    {
        return $this->childType !== null && $this->progressUnit === ProgressUnit::Issues;
    }

    /** A show follows an episode schedule. A series of issues has no seasons. */
    public function hasSeasons(): bool
    {
        return $this->isRoot() && $this->childType === MediaKind::Season->value;
    }

    /**
     * The catalog whose id a title of this type is named by, its ref: its
     * provider's, for a type at the top of a hierarchy. A part below one (a
     * season, an episode) is numbered inside its root and is named by none.
     */
    public function ownCatalog(): ?string
    {
        return $this->isRoot() ? $this->provider : null;
    }

    /**
     * Whether every attempt at a title of this type counts towards its
     * titles (a game, a book: dropped ones too), not only a finished one (a
     * film, an episode — a dropped film is not a watched film).
     */
    public function countsEveryAttempt(): bool
    {
        return $this->progressUnit !== null;
    }

    /**
     * A title released whole, once (a film): watched in one go, with no parts
     * and no counter. It opens in cinemas and comes home later — the two
     * moments a calendar and a creator's bell follow apart.
     */
    public function releasesWhole(): bool
    {
        return $this->isRoot() && $this->playable && $this->childType === null && $this->progressUnit === null;
    }

    /**
     * Whether a title of this type can start a new attempt beside its history:
     * every title that declares a status (a show its next cycle, a game or a
     * book a new attempt, a film its next viewing), and a container below one,
     * which starts its root over.
     */
    public function startsOver(): bool
    {
        return $this->takesOpenStatus() || $this->childType !== null;
    }

    /** Whether a position of this type holds an open attempt of its own (on hold, in progress): roots that declare a status. */
    public function takesOpenStatus(): bool
    {
        return $this->isRoot() && $this->userStatus;
    }

    /**
     * Whether a title of this type is in progress on its own: one that counts
     * its progress. A show is in progress through its episodes, a film is
     * watched or not.
     */
    public function takesProgressStatus(): bool
    {
        return $this->takesOpenStatus() && $this->progressUnit !== null;
    }
}
