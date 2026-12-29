import { RETIRE_DELAY } from '@/composables/useFinishedOnVisit';
import { useFinishedPlaying } from '@/composables/useFinishedPlaying';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { setPageProps, testPage } from '@/test/page';
import type { UserMediaState } from '@/types/generated';
import type { MediaSummary, PlayingEntry, UserStatesMap } from '@/types/media';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick, ref } from 'vue';

const DUNE = mediaSummary({ type: 'book', ref: 'b1', title: 'Dune', progressTotal: 400 });
const NOTES = mediaSummary({ type: 'book', ref: 'b2', title: 'Notes', progressTotal: null });
const HADES = mediaSummary({ type: 'game', ref: 'g1', title: 'Hades' });

const entry = (media: MediaSummary): PlayingEntry => ({ media, progress: null, nextPart: null, remainingShare: null, at: null });
const key = (media: MediaSummary) => `${media.type}:${media.ref}`;
let known: UserStatesMap = {};
const states = (map: UserStatesMap) => {
    known = { ...known, ...map };
    testPage.props.userStates = known;
};
const reading = (media: MediaSummary, state: Partial<UserMediaState> = {}) =>
    states({ [key(media)]: userState({ status: 'in_progress', ...state }) });

beforeEach(() => {
    useMediaTypes();
    vi.useFakeTimers();
    known = {};
    setPageProps({ userStates: {} });
});

afterEach(() => vi.useRealTimers());

function track(media: MediaSummary[], enabled = true) {
    const source = ref(media.map(entry));
    const scope = effectScope();
    const finished = scope.run(() =>
        useFinishedPlaying(
            () => source.value,
            () => enabled,
        ),
    )!;

    return { source, finished, scope };
}

describe('useFinishedPlaying', () => {
    it('keeps a card for a book that left the shelf with one more completed play, read to its last page', () => {
        reading(DUNE, { progress: 120 });
        const { source, finished } = track([DUNE]);

        states({ [key(DUNE)]: userState({ watched: true, plays: 1 }) });
        source.value = [];

        expect(finished.value).toEqual([{ media: DUNE, amount: 400 }]);
    });

    it('counts a book without a known length to the page it was last on', () => {
        reading(NOTES, { progress: 87 });
        const { source, finished } = track([NOTES]);

        states({ [key(NOTES)]: userState({ watched: true, plays: 1 }) });
        source.value = [];

        expect(finished.value).toEqual([{ media: NOTES, amount: 87 }]);
    });

    it('counts a game in the hours its finish recorded', () => {
        reading(HADES, { progress: 90 });
        const { source, finished } = track([HADES]);

        states({ [key(HADES)]: userState({ watched: true, plays: 1, playedAmount: 600 }) });
        source.value = [];

        expect(finished.value).toEqual([{ media: HADES, amount: 600 }]);
    });

    it('counts a second playthrough in its own hours, not the ones before it', () => {
        reading(HADES, { watched: true, plays: 1, playedAmount: 600, progress: 300 });
        const { source, finished } = track([HADES]);

        states({ [key(HADES)]: userState({ watched: true, plays: 2, playedAmount: 960 }) });
        source.value = [];

        expect(finished.value).toEqual([{ media: HADES, amount: 360 }]);
    });

    it('counts a game finished without hours recorded at the counter it was on', () => {
        reading(HADES, { progress: 90 });
        const { source, finished } = track([HADES]);

        states({ [key(HADES)]: userState({ watched: true, plays: 1 }) });
        source.value = [];

        expect(finished.value).toEqual([{ media: HADES, amount: 90 }]);
    });

    it('offers a card for a second read finished, too', () => {
        reading(DUNE, { watched: true, plays: 1, progress: 10 });
        const { source, finished } = track([DUNE]);

        states({ [key(DUNE)]: userState({ watched: true, plays: 2 }) });
        source.value = [];

        expect(finished.value).toHaveLength(1);
    });

    it('lets a title dropped, put on hold or rated already go without a card', () => {
        reading(DUNE);
        reading(HADES, { rating: 8 });
        reading(NOTES);
        const { source, finished } = track([DUNE, HADES, NOTES]);

        states({
            [key(DUNE)]: userState({ status: 'dropped' }),
            [key(HADES)]: userState({ watched: true, plays: 1, rating: 8 }),
            [key(NOTES)]: userState({ status: 'on_hold' }),
        });
        source.value = [];

        expect(finished.value).toEqual([]);
    });

    it('retires the card a beat after the title is rated', async () => {
        reading(DUNE);
        const { source, finished, scope } = track([DUNE]);
        states({ [key(DUNE)]: userState({ watched: true, plays: 1 }) });
        source.value = [];

        states({ [key(DUNE)]: userState({ watched: true, plays: 1, rating: 9 }) });
        await nextTick();
        vi.advanceTimersByTime(RETIRE_DELAY - 1);
        expect(finished.value).toHaveLength(1);

        vi.advanceTimersByTime(1);
        expect(finished.value).toEqual([]);
        scope.stop();
    });

    it('shows nothing when finished titles are not kept on screen', () => {
        reading(DUNE);
        const { source, finished } = track([DUNE], false);

        states({ [key(DUNE)]: userState({ watched: true, plays: 1 }) });
        source.value = [];

        expect(finished.value).toEqual([]);
    });
});

it('counts finished cycles for a comic even if the last issue was skipped', () => {
    const media = mediaSummary({ type: 'comic', ref: '42', progressTotal: 4 });
    states({ [key(media)]: userState({ watchedEpisodes: 3, airedEpisodes: 4, plays: 4, completedCycles: 0 }) });
    const { source, finished } = track([media]);
    const issues = { watchedEpisodes: 3, airedEpisodes: 4, skippedEpisodes: 1 };
    states({ [key(media)]: userState({ ...issues, plays: 4, watched: true, completedCycles: 1 }) });
    source.value = [];
    expect(finished.value).toEqual([{ media, amount: null }]);
});
