<?php

namespace App\Actions\Media;

use App\Accounts\UserCalendar;
use App\Actions\Library\MarkWatched;
use App\Catalog\IssueCatalog;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\TitleStore;
use App\Library\LibraryStates;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;

/** Look up the next part by the same gap the card shows. Recheck it after provider I/O. */
final readonly class MarkNextPart
{
    /** Allow a date correction and a competing write without chasing a moving target indefinitely. */
    private const MAX_SELECTIONS = 3;

    public function __construct(
        private IssueCatalog $issues,
        private MediaTypeRegistry $types,
        private LibraryStates $states,
        private TitleStore $titles,
        private MarkWatched $mark,
    ) {}

    public function execute(User $user, MediaItem $container, WatchedAt $at): ?MediaItem
    {
        $comic = $this->types->get($container->type)->hasIssues();
        if ($comic) {
            $this->issues->ensure($container);
            $this->issues->applyKnown($container);
        }

        for ($attempt = 0; $attempt < self::MAX_SELECTIONS; $attempt++) {
            $next = $this->states->resolveItem($user, $container)->nextEpisode;
            if ($next === null) {
                return null;
            }

            $target = $this->titles->stored($next->type, $next->ref);
            if ($comic && $target?->refreshed_at === null) {
                $target = $this->titles->persist($next->type, $next->ref, App::getLocale());
            }
            if ($target === null) {
                return null;
            }

            // If the compact index pointed at a future issue, read remaining
            // dates by page rather than looking up each issue separately.
            if ($comic && ! $target->hasAired(UserCalendar::of($user)->today())) {
                $this->issues->refresh($container, $this->issues->complete($container));

                continue;
            }

            $marked = DB::transaction(function () use ($user, $container, $target, $at): bool {
                $current = $this->states->resolveItem($user, $container)->nextEpisode;
                if ($current?->ref !== $target->provider_ref || $current->type !== $target->type) {
                    return false;
                }

                $this->mark->execute($user, $target, $at);

                return true;
            });
            if ($marked) {
                return $target;
            }
        }

        return null;
    }
}
