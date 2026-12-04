import { useFinishedOnVisit } from '@/composables/useFinishedOnVisit';
import { settledState, stateKey } from '@/stores/library';
import type { EpisodeSegment, MediaSummary, UpNextEntry } from '@/types/media';
import type { ComputedRef } from 'vue';

/** A show that ran out of episodes on this page — the card offered in place of its last entry. */
export type CompletedShow = {
    show: MediaSummary;
    watchedEpisodes: number;
    airedEpisodes: number;
    /** Carried over from the Up Next entry, for the bar's hover hint. */
    skippedEpisodes: number;
    watchedMinutes: number;
    segments: EpisodeSegment[];
};

/** What the episode this card was pointing at costs, priced as the server prices it. */
const episodeMinutes = (entry: UpNextEntry): number =>
    entry.episode.totalRuntime ?? (entry.remainingEpisodes > 0 ? Math.round(entry.remainingMinutes / entry.remainingEpisodes) : 0);

/**
 * The entry's own bar with one episode moved to its settled state — the bar
 * the next server render would draw. Runs are re-merged, so settling the
 * episode between two watched runs leaves one run, not three.
 */
const settle = (segments: EpisodeSegment[], position: number, state: EpisodeSegment['state']): EpisodeSegment[] => {
    const split: EpisodeSegment[] = [];
    let covered = 0;

    segments.forEach((segment) => {
        const first = covered + 1;
        covered += segment.episodes;

        if (position < first || position > covered) {
            split.push({ ...segment });

            return;
        }

        if (position > first) {
            split.push({ state: segment.state, episodes: position - first });
        }

        split.push({ state, episodes: 1 });

        if (position < covered) {
            split.push({ state: segment.state, episodes: covered - position });
        }
    });

    return split.reduce<EpisodeSegment[]>((runs, segment) => {
        const last = runs[runs.length - 1];

        if (last?.state === segment.state) {
            return [...runs.slice(0, -1), { state: last.state, episodes: last.episodes + segment.episodes }];
        }

        return [...runs, segment];
    }, []);
};

/**
 * Settling a finale drops the show from Up Next; this keeps a completion card
 * in its place for the rest of the visit ({@see useFinishedOnVisit}). Which
 * shows qualify is the backend's call (`closes`): running out mid-season is
 * not a finish and stays silent.
 */
export function useCompletedShows(source: () => UpNextEntry[], enabled: () => boolean): ComputedRef<CompletedShow[]> {
    return useFinishedOnVisit(
        source,
        {
            title: (entry) => entry.show,
            finished: (entry) => entry.closes !== null,
            card: (entry) => {
                // Everything aired is settled now — but settling the last gap by
                // skipping it is not watching it, so the card reads the episode's
                // own state rather than assuming a play. The settled one: the
                // write that played the finale still holds its card under the
                // loader, picturing the episode as it was before.
                const watched = settledState(stateKey(entry.episode)).watched;

                return {
                    show: entry.show,
                    watchedEpisodes: entry.watchedEpisodes + (watched ? 1 : 0),
                    airedEpisodes: entry.airedEpisodes,
                    skippedEpisodes: entry.skippedEpisodes + (watched ? 0 : 1),
                    // The last episode's runtime lands on the total the same way
                    // the next server render would add it. Where the provider left
                    // it blank, what the server charged for the episodes still
                    // waiting is exactly the price it would charge for this one.
                    watchedMinutes: entry.watchedMinutes + (watched ? episodeMinutes(entry) : 0),
                    segments: settle(entry.segments, entry.position, watched ? 'watched' : 'skipped'),
                };
            },
        },
        enabled,
    );
}
