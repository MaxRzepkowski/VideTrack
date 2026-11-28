<?php

namespace App\Integrations\WatchApps;

use App\Actions\Media\ResolveTitleDetails;
use App\Catalog\Data\MediaDetails;
use App\Catalog\ItemMetadata;
use App\Catalog\ProviderCalls;
use App\Models\User;

/**
 * The play button of a title page, in the app the viewer chose; null with
 * the button off or when that app cannot find the title.
 */
final readonly class PlayLinks
{
    public function __construct(
        private WatchAppRegistry $apps,
        private ResolveTitleDetails $titles,
    ) {}

    public function forFilm(User $viewer, MediaDetails $film): ?PlayLink
    {
        return $this->apps->chosenBy($viewer->preferences)?->link(
            PlayTarget::film($film->summary->provider, $film->summary->ref, ItemMetadata::fromDetails($film)->imdbId()),
        );
    }

    public function forShow(User $viewer, MediaDetails $show): ?PlayLink
    {
        return $this->apps->chosenBy($viewer->preferences)?->link(
            PlayTarget::show($show->summary->provider, $show->summary->ref, ItemMetadata::fromDetails($show)->imdbId()),
        );
    }

    /**
     * A season page, or an episode page with its number. The apps find a show
     * by its own ids, which a season's page does not carry: the show's page
     * is read for them, and only for a viewer who has an app chosen.
     */
    public function forPartOf(User $viewer, string $showRef, int $season, ?int $episode, string $locale): ?PlayLink
    {
        $app = $this->apps->chosenBy($viewer->preferences);

        if ($app === null) {
            return null;
        }

        // A show its provider cannot answer for leaves the button out, not the page.
        $show = (new ProviderCalls)->attempt(fn (): MediaDetails => $this->titles->execute($viewer, 'show', $showRef, $locale)->details, null);

        return $show === null ? null : $app->link(
            PlayTarget::show($show->summary->provider, $show->summary->ref, ItemMetadata::fromDetails($show)->imdbId(), $season, $episode),
        );
    }
}
