<?php

namespace App\Integrations\Stremio;

use App\Integrations\WatchApps\PlayLink;
use App\Integrations\WatchApps\PlayTarget;
use App\Integrations\WatchApps\WatchApp;

/**
 * Stremio's title page, the same path in the app and on the web: Cinemeta
 * keys films and shows by their IMDb id, an episode is "{show}:{season}:
 * {episode}", and a season is the show's page opened on that season's tab.
 * A title without an IMDb id has no page there.
 */
abstract class StremioLinks implements WatchApp
{
    /** Where the path is opened: the app's own scheme or the web app's route. */
    abstract protected function base(): string;

    /** A web app opens in a tab of its own, so VideTrack stays where it was. */
    abstract protected function opensBeside(): bool;

    public function link(PlayTarget $target): ?PlayLink
    {
        $id = $target->imdbId;

        if ($id === null) {
            return null;
        }

        $path = match (true) {
            ! $target->isShow => "detail/movie/{$id}/{$id}",
            $target->episode !== null => "detail/series/{$id}/{$id}:{$target->season}:{$target->episode}",
            $target->season !== null => "detail/series/{$id}?season={$target->season}",
            default => "detail/series/{$id}",
        };

        return new PlayLink($this->base().$path, $this->name(), opensBeside: $this->opensBeside());
    }
}
