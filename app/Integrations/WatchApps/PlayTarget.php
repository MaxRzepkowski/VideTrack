<?php

namespace App\Integrations\WatchApps;

/**
 * What the play button points at: a film, a show, or a season or episode of
 * one, by the ids the catalog holds for the film or the show.
 */
final readonly class PlayTarget
{
    private function __construct(
        public bool $isShow,
        /** The catalog that keys the film or the show, and its ref there. */
        public string $provider,
        public string $ref,
        public ?string $imdbId,
        public ?int $season,
        public ?int $episode,
    ) {}

    public static function film(string $provider, string $ref, ?string $imdbId): self
    {
        return new self(false, $provider, $ref, $imdbId, null, null);
    }

    /** A show, one of its seasons, or one episode of that season. */
    public static function show(string $provider, string $ref, ?string $imdbId, ?int $season = null, ?int $episode = null): self
    {
        return new self(true, $provider, $ref, $imdbId, $season, $season === null ? null : $episode);
    }

    /** A season or an episode rather than the whole show. */
    public function isPart(): bool
    {
        return $this->season !== null;
    }
}
