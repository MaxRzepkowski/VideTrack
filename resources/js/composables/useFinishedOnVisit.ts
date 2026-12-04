import { shownState, stateKey } from '@/stores/library';
import type { UserMediaState } from '@/types/generated';
import type { MediaSummary } from '@/types/media';
import { computed, onScopeDispose, ref, watch, watchEffect, type ComputedRef, type Ref } from 'vue';

/** How long a rated card stays up as confirmation before it retires. */
export const RETIRE_DELAY = 1200;

/** What a shelf says about its entries: which title each one is, and what card a finished one leaves behind. */
export type FinishRule<E, C> = {
    /** The title the entry stands for, and the one the card asks to rate. */
    title: (entry: E) => MediaSummary;
    /** Whether an entry gone from the shelf left it finished; `before` is its title's state at the last sighting. */
    finished: (entry: E, before: UserMediaState) => boolean;
    /** The card offered in the entry's place. */
    card: (entry: E, before: UserMediaState) => C;
};

/**
 * Finishing a title drops it from its shelf, which is the right thing for a
 * "what to carry on with" list but leaves the user with nothing to click at
 * the one moment they are most likely to want to rate what they just
 * finished. This puts a completion card in its place for the rest of the
 * visit.
 *
 * Nothing is persisted: a reload or any navigation rebuilds the shelf from
 * the server and the card is gone. Which departures count as a finish is the
 * shelf's rule, read off what the server says; a title already rated gets no
 * card, since the card has nothing to offer it.
 */
export function useFinishedOnVisit<E, C>(source: () => E[], rule: FinishRule<E, C>, enabled: () => boolean): ComputedRef<C[]> {
    const completed = ref(new Map<string, C>()) as Ref<Map<string, C>>;

    // States seen while the entry was still served. Once the title is
    // finished it leaves the payload, so "was this already rated" can only be
    // answered from the last sighting — including the very first one, before
    // anything happens on this page.
    let seen = new Map<string, UserMediaState>();

    const remember = (entries: E[]): void => {
        seen = new Map(entries.map((entry) => [stateKey(rule.title(entry)), shownState(stateKey(rule.title(entry)))]));
    };

    let previous: E[] = source();

    remember(previous);

    // Keys already counting down, so the timer is armed once per card.
    const retiring = new Set<string>();
    const timers: ReturnType<typeof setTimeout>[] = [];

    const sync = (entries: E[]): void => {
        if (entries === previous) {
            return;
        }

        const live = new Set(entries.map((entry) => stateKey(rule.title(entry))));

        previous.forEach((entry) => {
            const key = stateKey(rule.title(entry));
            const before = seen.get(key);

            if (live.has(key) || completed.value.has(key) || before === undefined || before.rating !== null) {
                return;
            }

            if (rule.finished(entry, before)) {
                completed.value.set(key, rule.card(entry, before));
            }
        });

        // A title the server serves again (a new episode aired, or the user
        // undid the finish) drops its card instead of sitting beside itself.
        live.forEach((key) => completed.value.delete(key));

        remember(entries);

        previous = entries;
    };

    // Rating the title is what the card exists for, so it retires once given —
    // but not on the same tick: the score stays up for a beat, otherwise the
    // card vanishes mid-click and nothing confirms the rating landed.
    watchEffect(() => {
        completed.value.forEach((_, key) => {
            if (retiring.has(key) || shownState(key).rating === null) {
                return;
            }

            retiring.add(key);
            timers.push(setTimeout(() => completed.value.delete(key), RETIRE_DELAY));
        });
    });

    onScopeDispose(() => timers.forEach(clearTimeout));

    // Synchronously, so the cards are in step the moment the entries change —
    // the next read already sees the title that just left.
    watch(source, sync, { flush: 'sync' });

    return computed(() => (enabled() ? [...completed.value.values()].reverse() : []));
}
