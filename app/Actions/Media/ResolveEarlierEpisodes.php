<?php

namespace App\Actions\Media;

use App\Accounts\UserCalendar;
use App\Catalog\Data\CascadeLeaf;
use App\Catalog\Data\MediaSummary;
use App\Catalog\Hierarchy;
use App\Catalog\HierarchyPath;
use App\Catalog\TitleStore;
use App\Library\Data\EarlierRun;
use App\Library\Data\EpisodePointer;
use App\Library\EarlierEpisodes;
use App\Models\User;

/**
 * What marking an episode watched could mark along with it: the aired episodes
 * before it, for a user with no history in the show. A show nobody touched has
 * no stored tree, so its episodes are read from the provider.
 */
final readonly class ResolveEarlierEpisodes
{
    public function __construct(
        private TitleStore $titles,
        private Hierarchy $hierarchy,
        private HierarchyPath $path,
        private EarlierEpisodes $earlier,
    ) {}

    /** @return EarlierRun|null null when there is none, for a special, and for an episode its stored show does not hold yet */
    public function execute(User $user, string $type, string $ref, string $locale): ?EarlierRun
    {
        $episode = $this->titles->stored($type, $ref);

        if ($episode !== null) {
            $show = $this->hierarchy->rootOf($episode);

            return EarlierRun::of(array_map(EpisodePointer::to(...), $this->earlier->before($user, $episode, $show)));
        }

        $show = $this->path->rootOf($type, $ref);

        // A stored show the provider has just added an episode to: what the
        // user watched of it is known, but not where the new episode stands.
        if ($this->titles->stored($show->type, $show->ref) !== null) {
            return null;
        }

        $today = UserCalendar::of($user)->today();
        $episodes = array_map(fn (MediaSummary $listed): CascadeLeaf => CascadeLeaf::listed($listed, $today), $this->path->regularEpisodes($show, $locale));
        usort($episodes, CascadeLeaf::compare(...));

        return EarlierRun::of(array_map(EpisodePointer::to(...), CascadeLeaf::airedBefore($episodes, $ref)));
    }
}
