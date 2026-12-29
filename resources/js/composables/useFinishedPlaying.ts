import { useFinishedOnVisit } from '@/composables/useFinishedOnVisit';
import { usesIssues } from '@/lib/mediaTypes';
import { isPositionCounter, progressInputMax, timesFinished } from '@/lib/progress';
import { settledState, stateKey } from '@/stores/library';
import type { MediaSummary, PlayingEntry } from '@/types/media';
import type { ComputedRef } from 'vue';

/** A game, book, manga or comic finished on this page — the card offered in place of its entry. */
export type FinishedPlaying = {
    media: MediaSummary;
    /** Where its counter ends: the last page of a book, the hours a game took. */
    amount: number | null;
};

/**
 * Finishing a title on the Currently Playing / Reading shelves drops it from
 * them; this keeps a completion card in its place for the rest of the visit
 * ({@see useFinishedOnVisit}). A finish is what the server says it is: the
 * title has one more completed play than when it was last seen. Dropping it,
 * putting it on hold or taking a session back leaves the count alone, and
 * the title just goes.
 */
export function useFinishedPlaying(source: () => PlayingEntry[], enabled: () => boolean): ComputedRef<FinishedPlaying[]> {
    return useFinishedOnVisit(
        source,
        {
            title: (entry) => entry.media,
            finished: (entry, before) => timesFinished(entry.media, settledState(stateKey(entry.media))) > timesFinished(entry.media, before),
            card: (entry, before) => {
                const state = settledState(stateKey(entry.media));

                if (usesIssues(entry.media.type)) {
                    return { media: entry.media, amount: null };
                }

                const total = progressInputMax(entry.media);

                // A position counter reads as read to the end. A game reads
                // the hours of this playthrough, as its shelf card did: what
                // the finish added to the title's played time, which takes in
                // hours entered while finishing; with none recorded, the
                // counter as it stood.
                const added = (state.playedAmount ?? 0) - (before.playedAmount ?? 0);
                const amount = isPositionCounter(entry.media) ? (total ?? before.progress ?? 0) : added > 0 ? added : (before.progress ?? 0);

                return { media: entry.media, amount };
            },
        },
        enabled,
    );
}
