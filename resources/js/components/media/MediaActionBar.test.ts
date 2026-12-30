import MediaActionBar from '@/components/media/MediaActionBar.vue';
import { useMediaModals } from '@/composables/useMediaModals';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { setPageProps } from '@/test/page';
import type { UserMediaState } from '@/types/generated';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

const game = mediaSummary({ type: 'game', ref: 'g1' });

beforeEach(() => useMediaTypes());

/** The wide bar's status cell, as the bar draws it for a game in this state. */
function statusCell(state: Partial<UserMediaState>) {
    setPageProps({ userLists: [], userStates: { 'game:g1': userState(state) } });

    return mount(MediaActionBar, { props: { media: game } }).findAll('button[aria-haspopup="dialog"]')[1];
}

/** The narrow card's "…" menu, opened from the keyboard, as its rows read for a game in this state. */
async function menuRows(state: Partial<UserMediaState>): Promise<string[]> {
    setPageProps({ userLists: [], userStates: { 'game:g1': userState(state) } });
    const bar = mount(MediaActionBar, { props: { media: game }, attachTo: document.body });
    await bar.find('button[aria-haspopup="menu"]').trigger('keydown', { key: 'Enter' });
    await flushPromises();

    // Each row's name and, under it, where the title stands.
    return [...document.querySelectorAll('[role="menuitem"]')].map((row) =>
        [...row.querySelectorAll(':scope > span:nth-child(2) > span')].map((line) => line.textContent?.trim()).join(' / '),
    );
}

afterEach(() => {
    useMediaModals().close();
    document.body.innerHTML = '';
});

describe('the narrow card menu', () => {
    it.each(['rate', 'lists'] as const)('opens the %s dialog after the menu closes', async (name) => {
        await menuRows({});
        const items = document.querySelectorAll<HTMLButtonElement>('[role="menuitem"]');
        items[name === 'rate' ? 0 : 1]?.click();
        await flushPromises();

        expect(document.querySelector('[role="menu"]')).toBeNull();
        expect(useMediaModals().modals[name]).toEqual(game);
    });

    it('says where an untouched title stands with each mark', async () => {
        expect(await menuRows({})).toEqual(['Rate / Not rated', 'Add to list / Not on any list', 'Add to favorites']);
    });

    it('says the rating, the lists and the heart a title holds', async () => {
        expect(await menuRows({ rating: 7, listIds: [3, 5], favorite: true })).toEqual([
            'Rate / Rated 7/10',
            'Manage lists / On 2 lists',
            'Remove from favorites / In favorites',
        ]);
    });
});

describe('MediaActionBar', () => {
    it.each([
        ['finished', { watched: true }, '--color-action-watched'],
        ['finished and started again', { watched: true, status: 'in_progress' }, '--color-status-progress'],
        ['finished and then dropped', { watched: true, status: 'dropped' }, '--color-status-dropped'],
        ['finished and put on hold', { watched: true, status: 'on_hold' }, '--color-status-onhold'],
    ] as const)('colours a game %s as the status card does', (_, state, colour) => {
        expect(statusCell(state)?.attributes('style')).toContain(colour);
    });

    it('leaves an untouched game uncoloured', () => {
        expect(statusCell({})?.attributes('style')).toBeUndefined();
    });

    it('is named by what a click does, and described by where the title stands', () => {
        const described = (cell: ReturnType<typeof statusCell>) => document.getElementById(cell?.attributes('aria-describedby') ?? '')?.textContent;
        const finished = statusCell({ watched: true, watchedAt: '2026-03-12T20:00:00+00:00', plays: 2 });

        expect(finished?.attributes('aria-label')).toBe('Change status');
        expect(described(finished)).toBe('Completed March 12, 2026 – 2×');

        // Started again: the status speaks, not the last finish.
        const restarted = statusCell({ watched: true, watchedAt: '2026-03-12T20:00:00+00:00', plays: 2, status: 'in_progress' });

        expect(restarted?.attributes('aria-label')).toBe('Change status');
        expect(described(restarted)).toBe('In progress');
    });

    it('names the rating cell by the score it shows, then what a click does', () => {
        setPageProps({ userLists: [], userStates: { 'game:g1': userState({}) } });
        const cells = mount(MediaActionBar, { props: { media: { ...game, communityRating: 8.5 } } }).findAll('button[aria-haspopup="dialog"]');

        expect(cells.at(-1)?.attributes('aria-label')).toBe('Community rating 85%, rate it');
    });
});

it.each(['comic', 'issue'])('keeps the star clickable without repeating N/A for %s', (type) => {
    setPageProps({ userLists: [], userStates: {} });
    const bar = mount(MediaActionBar, { props: { media: mediaSummary({ type, communityRating: null }) } });
    expect(bar.text()).not.toContain('N/A');
    expect(bar.find('button[aria-label="Rate"]').exists()).toBe(true);
});

it('names the status action without promising a reading before the first release', () => {
    const media = mediaSummary({ type: 'comic', ref: '42' });
    setPageProps({ userLists: [], userStates: { 'comic:42': userState({ airedEpisodes: 0, nextEpisode: null }) } });
    const bar = mount(MediaActionBar, { props: { media } });
    expect(bar.findAll('button[aria-label="Change status"]')).toHaveLength(2);
    expect(bar.find('button[aria-label="Start reading"]').exists()).toBe(false);
});
