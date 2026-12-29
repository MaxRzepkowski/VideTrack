import ActivityPanel from '@/components/users/ActivityPanel.vue';
import UserActivity from '@/pages/users/UserActivity.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { answerConfirm } from '@/test/confirm';
import { openFilters } from '@/test/dom';
import { mediaSummary, profile, useMediaTypes } from '@/test/factories';
import { appLayoutStub } from '@/test/stubs';
import type { ActivityEntry, ActivityFilters } from '@/types/media';
import { flushPromises, mount, shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const actions = { deletePlay: vi.fn(), rate: vi.fn(), setFavorite: vi.fn() };

// The writes are the test's to watch; what a card reads (its state, whether it is busy) stays the real one.
vi.mock('@/composables/useMediaActions', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@/composables/useMediaActions')>();

    return { ...actual, useMediaActions: () => ({ ...actual.useMediaActions(), ...actions }) };
});
vi.mock('@/composables/useReloadAfterWrites', () => ({ useReloadAfterWrites: vi.fn() }));
vi.mock('@/composables/useConfirm', () => import('@/test/confirm'));

const filters: ActivityFilters = {
    sort: 'activity',
    dir: 'desc',
    q: null,
    group: 'grid',
    genre: null,
    type: null,
    status: null,
    from: null,
    to: null,
    hideRated: false,
    hideListed: false,
    byCompletions: false,
};

const entry: ActivityEntry = {
    id: 7,
    at: '2026-10-01T20:00:00Z',
    media: mediaSummary({ title: 'Heat' }),
    day: null,
    rating: null,
    outcome: null,
    completions: null,
};

function page(panel: 'history' | 'ratings' | 'favorites') {
    return shallowMount(UserActivity, {
        props: {
            panel,
            profile: profile({ memberSince: '2026-01-01' }),
            isOwner: true,
            entries: [entry],
            pagination: null,
            filters,
            genreOptions: [],
            typeOptions: [],
            sortOptions: ['activity'],
            ownerRatingsShown: false,
        },
        global: { stubs: { AppLayout: appLayoutStub } },
    });
}

async function removeFrom(panel: 'history' | 'ratings' | 'favorites'): Promise<ReturnType<typeof page>> {
    const wrapper = page(panel);

    wrapper.findComponent(ActivityPanel).vm.$emit('remove', entry);
    await flushPromises();

    return wrapper;
}

beforeEach(() => {
    useMediaTypes();
    vi.clearAllMocks();
    answerConfirm.mockResolvedValue(true);
});

describe('UserActivity', () => {
    it('removes a play from the history once the user agrees', async () => {
        await removeFrom('history');

        expect(answerConfirm.mock.lastCall?.[0].message).toBe('This play leaves your history and statistics. This cannot be undone.');
        expect(actions.deletePlay).toHaveBeenCalledWith(entry.media, 7);
    });

    it('clears a rating, and takes a heart back, each from its own panel', async () => {
        await removeFrom('ratings');
        expect(actions.rate).toHaveBeenCalledWith(entry.media, null);

        await removeFrom('favorites');
        expect(actions.setFavorite).toHaveBeenCalledWith(entry.media, false);
    });

    it('leaves everything as it was when the user backs out', async () => {
        answerConfirm.mockResolvedValue(false);

        await removeFrom('history');

        expect(actions.deletePlay).not.toHaveBeenCalled();
    });

    it('sets the panel up for what it lists', () => {
        const history = page('history').findComponent(ActivityPanel);
        const favorites = page('favorites').findComponent(ActivityPanel);

        expect(history.props('routeName')).toBe('users.history');
        expect(history.props('withStatus')).toBe(true);
        expect(favorites.props('sortLabel')).toBeNull();
        expect(favorites.props('removeLabel')).toBe('Remove from favorites');
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const wrapper = mount(UserActivity, {
            props: {
                panel: 'history',
                profile: profile({ memberSince: '2026-01-01' }),
                isOwner: true,
                entries: [
                    entry,
                    { ...entry, id: 8, media: mediaSummary({ ref: '2', title: 'Dune', posterPath: '/dune.jpg' }), rating: 8, completions: 2 },
                    {
                        ...entry,
                        id: 9,
                        at: '2026-09-20T20:00:00Z',
                        media: mediaSummary({
                            type: 'episode',
                            ref: '95396:1:1',
                            title: 'Good News About Hell',
                            number: 1,
                            extra: { seasonNumber: 1 },
                        }),
                    },
                ],
                pagination: { currentPage: 1, totalPages: 3, total: 60 },
                filters,
                genreOptions: ['Drama', 'Science Fiction'],
                typeOptions: ['movie', 'episode'],
                sortOptions: ['activity', 'title', 'my_rating'],
                ownerRatingsShown: false,
            },
            global: { stubs: { AppLayout: appLayoutStub } },
        });

        await openFilters(wrapper);

        await expectAccessible(wrapper);
    });
});

it('keeps printed issue numbers and removes only the selected entry when a reading repeats', async () => {
    const media = mediaSummary({
        type: 'issue',
        ref: '42:99',
        number: 501,
        title: 'The Signal',
        extra: { issueNumber: '500A', showTitle: 'The Coast' },
    });
    const first = { ...entry, media, id: 8 };
    const again = { ...entry, media, id: 9 };
    const wrapper = mount(UserActivity, {
        props: {
            panel: 'history',
            profile: profile(),
            isOwner: true,
            entries: [first, again],
            pagination: null,
            filters,
            genreOptions: [],
            typeOptions: ['issue'],
            sortOptions: ['activity'],
            ownerRatingsShown: false,
        },
        global: { stubs: { AppLayout: appLayoutStub } },
    });
    try {
        expect(wrapper.text()).toContain('#500A');
        expect(wrapper.text()).toContain('The Coast');
        expect(wrapper.text()).not.toContain('501');
        const remove = wrapper.findAll('button[aria-label*="Remove this entry"]');
        expect(remove).toHaveLength(2);
        await remove[1]?.trigger('click');
        await flushPromises();
        expect(answerConfirm.mock.lastCall?.[0].message).toContain('This entry will be removed');
        expect(actions.deletePlay).toHaveBeenCalledTimes(1);
        expect(actions.deletePlay).toHaveBeenCalledWith(media, 9);
    } finally {
        wrapper.unmount();
    }
});
