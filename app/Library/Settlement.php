<?php

namespace App\Library;

use App\Catalog\Data\CascadeLeaf;

/**
 * How far one cycle has settled a container's leaves — the attempt model's one
 * rule for "done", whoever asks it (the state on every card, dropping, marking
 * a container watched, the history of past cycles).
 *
 * A leaf is settled by any entry of its own in the cycle, or by its season's
 * drop: the gap moves past it, though it was not watched. A container is
 * completed when every aired leaf is settled and at least one aired leaf was
 * really watched — a skipped season settles gaps, but cannot finish a cycle
 * nobody watched.
 */
final readonly class Settlement
{
    /**
     * @param  array<int, int>  $completions  leaf id => its completed entries in the cycle; a leaf with any entry is present
     * @param  array<int, mixed>  $drops  container id => its drop in the cycle
     */
    public function __construct(
        private array $completions,
        private array $drops,
    ) {}

    public function settles(int $leafId, ?int $parentId): bool
    {
        return isset($this->completions[$leafId]) || ($parentId !== null && isset($this->drops[$parentId]));
    }

    public function watched(int $leafId): bool
    {
        return ($this->completions[$leafId] ?? 0) > 0;
    }

    /**
     * @param  array<int, int|null>  $aired  aired leaf id => its parent's id
     */
    public function completes(array $aired): bool
    {
        if ($aired === []) {
            return false;
        }

        $watched = false;

        foreach ($aired as $leafId => $parentId) {
            if (! $this->settles($leafId, $parentId)) {
                return false;
            }

            $watched = $watched || $this->watched($leafId);
        }

        return $watched;
    }

    /** The same cycle, but this container's own drop no longer settles its leaves. */
    public function withoutDropOf(int $containerId): self
    {
        $drops = $this->drops;
        unset($drops[$containerId]);

        return new self($this->completions, $drops);
    }

    /**
     * The first unsettled aired leaf in hierarchy order — the shared "first
     * gap" behind nextEpisode and the in-progress pointer — and which aired
     * leaf of the container it is, counted across seasons from 1: the
     * numerator of "episode 100 of 143", which S06E02 alone cannot say.
     * Any entry settles a leaf (a skipped episode is deliberately settled),
     * and a skipped season settles all of its episodes.
     *
     * @param  list<CascadeLeaf>  $leaves  in hierarchy order
     * @return array{leaf: CascadeLeaf, position: int}|null
     */
    public function firstGap(array $leaves): ?array
    {
        $gap = null;
        $position = 0;

        foreach ($leaves as $leaf) {
            if (! $leaf->aired) {
                continue;
            }

            if ($gap === null) {
                $position++;

                if (! $this->settles($leaf->id, $leaf->parentId)) {
                    $gap = $leaf;
                }

                continue;
            }

            // Leaves numbered alike (a provider leaving episode numbers out)
            // stand level with the gap and count up to it.
            if (CascadeLeaf::compare($leaf, $gap) !== 0) {
                break;
            }

            $position++;
        }

        return $gap === null ? null : ['leaf' => $gap, 'position' => $position];
    }

    /**
     * The aired leaves as the progress bar draws them, run-length encoded so
     * a 1213-episode show costs a handful of runs instead of 1213 entries.
     *
     * @param  list<CascadeLeaf>  $aired
     * @return list<array{state: EpisodeState, episodes: int}>
     */
    public function segments(array $aired): array
    {
        $segments = [];

        foreach ($aired as $leaf) {
            // A skipped episode settles the gap without ever
            // claiming to have been seen — the bar draws it as a hole.
            $state = match (true) {
                $this->watched($leaf->id) => EpisodeState::Watched,
                $this->settles($leaf->id, $leaf->parentId) => EpisodeState::Skipped,
                default => EpisodeState::Pending,
            };

            $last = array_key_last($segments);

            if ($last !== null && $segments[$last]['state'] === $state) {
                $segments[$last]['episodes']++;
            } else {
                $segments[] = ['state' => $state, 'episodes' => 1];
            }
        }

        return $segments;
    }
}
