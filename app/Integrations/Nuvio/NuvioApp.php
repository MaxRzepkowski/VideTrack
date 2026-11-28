<?php

namespace App\Integrations\Nuvio;

use App\Catalog\Providers\Tmdb\TmdbProvider;
use App\Integrations\WatchApps\PlayLink;
use App\Integrations\WatchApps\PlayTarget;
use App\Integrations\WatchApps\WatchApp;

/**
 * Nuvio's title page, through its nuvio:// links (nuvio.tv/docs/deep-links).
 * Its links name a film or a show and nothing below: a season or an episode
 * opens the show. It looks titles up by IMDb id, or by TMDB id where we have
 * no IMDb one.
 */
final class NuvioApp implements WatchApp
{
    public const CODE = 'nuvio';

    public function name(): string
    {
        return 'Nuvio';
    }

    public function link(PlayTarget $target): ?PlayLink
    {
        $type = $target->isShow ? 'series' : 'movie';

        $url = match (true) {
            $target->imdbId !== null => "nuvio://imdb/{$type}/{$target->imdbId}",
            $target->provider === TmdbProvider::CODE => "nuvio://tmdb/{$type}/".rawurlencode($target->ref),
            default => null,
        };

        return $url === null ? null : new PlayLink($url, $this->name(), wholeShow: $target->isPart());
    }
}
