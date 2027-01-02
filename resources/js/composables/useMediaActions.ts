import { choose } from '@/composables/useConfirm';
import { countLabel } from '@/lib/counts';
import { jsonFetch, type JsonFetchOptions } from '@/lib/http';
import { backlogOf, createListWithEntry } from '@/lib/lists';
import { hasCycles, isPlayable, mediaTypeDefinition, usesIssues } from '@/lib/mediaTypes';
import { shownStatus } from '@/lib/status';
import { episodeLeft, type CycleTarget } from '@/lib/statusWindow';
import { nextFollowMode } from '@/lib/tracking';
import { absorbUserStates, displayedState, isBusyKey, settledState, stateKey, writeState } from '@/stores/library';
import type { SharedData } from '@/types';
import type { AttemptStatus, EpisodeChoice, UserMediaState } from '@/types/generated';
import type { MediaPosition, MediaSummary, PlayCorrection, UserStatesMap, WatchedAtChoice } from '@/types/media';
import { usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { watch, type ComputedRef, type MaybeRefOrGetter } from 'vue';

export { absorbUserStates, shownState, stateKey, useCardBusy } from '@/stores/library';

/** Absorb a page's deferred `deferredUserStates` prop each time it lands. */
export function useDeferredUserStates(states: () => UserStatesMap | undefined): void {
    watch(states, (value) => value && absorbUserStates(value), { immediate: true });
}

/**
 * What a user can do to a title, each action one call of API v1 (through the
 * session, `ui/v1`). The state on screen comes from the library store, which
 * takes it from the server's answer — no action predicts its outcome.
 */
export function useMediaActions() {
    const page = usePage<SharedData>();

    // Accepts a getter so a long-lived component (e.g. an Up Next card reused
    // for the next episode) tracks the summary it currently renders, not the
    // one it mounted with.
    const stateOf = (media: MaybeRefOrGetter<MediaSummary>): ComputedRef<UserMediaState> => displayedState(media);

    const target = (media: MediaPosition) => ({ type: media.type, ref: media.ref });

    const send = (media: MediaPosition, name: string, options: JsonFetchOptions): Promise<boolean> =>
        writeState(media, () => jsonFetch(route(name, target(media)), options));

    const postPlay = async (media: MediaPosition, body: object, stillHere: () => boolean): Promise<Response | null> => {
        const url = route('ui.media.plays.store', target(media));
        if (!usesIssues(media.type) || !mediaTypeDefinition(media.type).playable) {
            return jsonFetch(url, { method: 'POST', body });
        }

        const response = await jsonFetch(url, { method: 'POST', body: { ...body, ask_earlier: true } });
        if (response.status !== 409) return response;
        const gap = (await response.clone().json()).meta?.earlierIssues;
        if (!Number.isInteger(gap) || gap < 1) return response;
        if (!stillHere()) return null;

        const drop = await choose({
            title: trans('media.drop_earlier_title'),
            message: countLabel('media.drop_earlier_message', gap),
            confirmLabel: trans('media.drop_earlier'),
            declineLabel: trans('media.keep_earlier'),
        });
        if (drop === null || !stillHere()) return null;

        return jsonFetch(url, { method: 'POST', body: drop ? { ...body, drop_earlier: gap } : body });
    };

    const wholeTitle = (media: MediaPosition, watchedAt: WatchedAtChoice, amount: number | null = null) =>
        mediaTypeDefinition(media.type).childType !== null && usesIssues(media.type)
            ? { watched_at: watchedAt, all_issues: true }
            : { watched_at: watchedAt, amount };

    const nextPart = (media: MediaPosition, watchedAt: WatchedAtChoice) =>
        usesIssues(media.type) ? { watched_at: watchedAt, next_issue: true } : { watched_at: watchedAt, next_episode: true };

    /**
     * @param options.amount what the completion took: a game's hours, the position a reading reached
     * @param options.withEarlier an episode alone, the first logged in its show: the ones before it are marked along with it
     */
    const markWatched = (
        media: MediaPosition,
        watchedAt: WatchedAtChoice,
        { amount = null, withEarlier = false }: { amount?: number | null; withEarlier?: boolean } = {},
    ): void => {
        const body = { ...wholeTitle(media, watchedAt, amount), ...(withEarlier ? { mark_earlier: true } : {}) };

        void writeState(media, (stillHere) => postPlay(media, body, stillHere));
    };

    /** An untouched series takes the whole run. After the first part, advance one gap at a time. */
    const shortcutMark = (media: MediaPosition) => {
        const state = settledState(stateKey(media));

        if (state.status !== null || state.watched) {
            return null;
        }

        if (!mediaTypeDefinition(media.type).playable) {
            if (!episodeLeft(state)) return null;
            if (shownStatus(state, true) === 'underWay') return nextPart(media, 'now');
        }

        return wholeTitle(media, 'now');
    };

    /**
     * The right-click shortcut ({@see shortcutMark}). Read when the request
     * would go out, so a second quick click finds the first one landed: no
     * extra viewing of a title, the episode after the one just logged. With
     * nothing to send and no write under way, the click puts up no loader:
     * a card that spins and comes back unchanged reads as a failed save.
     */
    const markWatchedShortcut = (media: MediaPosition): void => {
        if (!isBusyKey(stateKey(media)) && shortcutMark(media) === null) {
            return;
        }

        void writeState(media, async (stillHere) => {
            const body = shortcutMark(media);

            return body === null ? null : postPlay(media, body, stillHere);
        });
    };

    /**
     * Start a container, or carry on with it: the play lands on the episode
     * next in line, not on every episode of it. Which episode that is stays a server
     * question, asked when the request goes out — the client holds a show, a
     * title it has never touched carries no hierarchy at all, and two quick
     * clicks must log two episodes, not the same one twice.
     */
    const markNextEpisodeWatched = (media: MediaSummary, watchedAt: WatchedAtChoice): void => {
        void send(media, 'ui.media.plays.store', { method: 'POST', body: nextPart(media, watchedAt) });
    };

    /**
     * Session progress on flat progress types (games): `add` appends a
     * session, `set` overwrites the counter from the progress editor.
     */
    const logProgress = (media: MediaSummary, change: { add?: number; set?: number }): void => {
        void send(media, 'ui.media.progress.update', { method: 'PUT', body: change });
    };

    const cycleTarget = (media: MediaSummary, { cycle, cycleId }: CycleTarget) => {
        if (!hasCycles(media.type)) return undefined;
        return cycle > 1 && cycleId !== undefined ? { cycle, cycle_id: cycleId } : { cycle };
    };

    const unmarkWatched = (media: MediaSummary, cycle: CycleTarget): void => {
        void send(media, 'ui.media.plays.destroy', { method: 'DELETE', body: cycleTarget(media, cycle) });
    };

    /** Start a container over: nothing is deleted, the counters start from zero. */
    const startRewatch = (media: MediaSummary): void => {
        void send(media, 'ui.media.cycles.store', { method: 'POST' });
    };

    /**
     * A new attempt beside the history, which stays as it is: a show begins a
     * new cycle; any other title takes the new attempt's status, a closed one
     * dated and with its count.
     */
    const startOver = (
        media: MediaSummary,
        attempt: { status: AttemptStatus; watchedAt?: WatchedAtChoice; amount?: number | null } | null = null,
    ): void => {
        void send(media, 'ui.media.attempts.store', {
            method: 'POST',
            body: attempt === null ? {} : { status: attempt.status, watched_at: attempt.watchedAt ?? 'now', amount: attempt.amount ?? null },
        });
    };

    /**
     * Undo the newest reset: the plays it collected are deleted and the cycle
     * before it stands as it did. Destructive by design:
     * the modal asks once, saying how many viewings go. The cycle is read at
     * the click, not when the request goes out: a second click queued behind
     * the first must be refused, not cancel the cycle under it.
     */
    const cancelRewatch = (media: MediaSummary, cycle: CycleTarget = settledState(stateKey(media))): void => {
        void send(media, 'ui.media.cycles.destroy', { method: 'DELETE', body: cycleTarget(media, cycle) });
    };

    /** Correct one history entry; what the correction leaves out stays. */
    const updatePlay = (media: MediaSummary, playId: number, correction: PlayCorrection): Promise<boolean> =>
        writeState(media, () => jsonFetch(route('ui.plays.update', { play: playId }), { method: 'PATCH', body: correction }));

    /** Remove one history entry, not the whole title. */
    const deletePlay = (media: MediaSummary, playId: number): Promise<boolean> =>
        writeState(media, () => jsonFetch(route('ui.plays.destroy', { play: playId }), { method: 'DELETE' }));

    const movePartHistory = (media: MediaSummary, episode: EpisodeChoice): Promise<boolean> =>
        send(media, 'ui.media.history.moves.store', { method: 'POST', body: { target_id: episode.id, target_ref: episode.ref } });

    const rate = (media: MediaSummary, rating: number | null): void => {
        void (rating === null
            ? send(media, 'ui.media.rating.destroy', { method: 'DELETE' })
            : send(media, 'ui.media.rating.update', { method: 'PUT', body: { rating } }));
    };

    const setFavorite = (media: MediaSummary, favorite: boolean): void => {
        void send(media, 'ui.media.favorite.update', { method: 'PUT', body: { favorite } });
    };

    // The toggles below read the state they flip when their request goes out,
    // after the title's earlier writes have landed: two quick clicks flip
    // twice instead of sending the same picture twice.

    const toggleFavorite = (media: MediaSummary): void => {
        void writeState(media, () =>
            jsonFetch(route('ui.media.favorite.update', target(media)), {
                method: 'PUT',
                body: { favorite: !settledState(stateKey(media)).favorite },
            }),
        );
    };

    /** Bell exception on a hierarchy root: 'follow' forces, 'mute' silences, null hands back to the matrix. */
    const setFollow = (media: MediaSummary, mode: UserMediaState['follow']): void => {
        void send(media, 'ui.media.follow.update', { method: 'PUT', body: { mode } });
    };

    /** One click on the bell walks its cycle ({@see nextFollowMode}). */
    const cycleFollow = (media: MediaSummary): void => {
        void writeState(media, () =>
            jsonFetch(route('ui.media.follow.update', target(media)), {
                method: 'PUT',
                body: { mode: nextFollowMode(settledState(stateKey(media))) },
            }),
        );
    };

    /** Puts the title on one list or takes it off, its other memberships staying; reloads what it names after. */
    const putOnList = (media: MediaSummary, listId: number, reload: string[]): void => {
        void writeState(
            media,
            () => {
                const ids = settledState(stateKey(media)).listIds;

                return jsonFetch(route('ui.media.lists.update', target(media)), {
                    method: 'PUT',
                    body: { list_ids: ids.includes(listId) ? ids.filter((id) => id !== listId) : [...ids, listId] },
                });
            },
            reload,
        );
    };

    /**
     * A tick in the lists dialog. The dialog counts what each list holds, and
     * only the server knows that, so the tick reloads the lists too.
     */
    const toggleList = (media: MediaSummary, listId: number): void => putOnList(media, listId, ['userLists']);

    /**
     * Quick toggle of the system watchlist alone, from a card: no count is on
     * screen there, and a reload would keep the card's loader up for nothing.
     */
    const toggleWatchlist = (media: MediaSummary): void => {
        const watchlist = backlogOf(page.props.userLists);

        if (watchlist) {
            putOnList(media, watchlist.id, []);
        }
    };

    /**
     * Quick-create from the lists modal: the list, then the title on it, under
     * one loader. The new list reaches the modal with the user's lists, which
     * the page reloads once the title is on it.
     */
    const createListWithItem = (media: MediaSummary, title: string): void => {
        void writeState(media, () => createListWithEntry(title, (list) => route('ui.media.lists.attach', { ...target(media), list })), ['userLists']);
    };

    /**
     * Dropping is a dated history entry: it can carry the hours sunk into the
     * attempt (progress types) and the moment it happened ('now' | 'release' |
     * ISO date — same convention as logging a play). Null clears the status,
     * which resumes the attempt. An action on a completion names the entry
     * the user saw, even when the write waits behind another one.
     */
    const setStatus = (
        media: MediaSummary,
        status: UserMediaState['status'],
        { amount = null, droppedAt = null, playId }: { amount?: number | null; droppedAt?: WatchedAtChoice | null; playId?: number } = {},
    ): void => {
        void send(media, 'ui.media.status.update', {
            method: 'PUT',
            body: { status, amount, dropped_at: droppedAt, ...(playId === undefined ? {} : { play_id: playId }) },
        });
    };

    /**
     * Throw the open attempt away — the status and every session logged into
     * it. Distinct from clearing the status, which keeps them.
     */
    const discardProgress = (media: MediaSummary, cycle: CycleTarget): void => {
        void send(media, 'ui.media.status.update', {
            method: 'PUT',
            body: { status: null, amount: null, dropped_at: null, discard_progress: true, ...cycleTarget(media, cycle) },
        });
    };

    return {
        stateOf,
        isPlayable,
        markWatched,
        markWatchedShortcut,
        markNextEpisodeWatched,
        unmarkWatched,
        startRewatch,
        startOver,
        cancelRewatch,
        updatePlay,
        deletePlay,
        movePartHistory,
        rate,
        setFavorite,
        toggleFavorite,
        setFollow,
        cycleFollow,
        toggleList,
        toggleWatchlist,
        createListWithItem,
        setStatus,
        discardProgress,
        logProgress,
    };
}
