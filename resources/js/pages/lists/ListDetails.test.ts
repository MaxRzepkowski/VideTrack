import ListDetails from '@/pages/lists/ListDetails.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed, nthLabelled, openFilters } from '@/test/dom';
import { listDetails, listItemEntry, mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { answerWith, refusal, reloadAtOnce, sent } from '@/test/http';
import { setPageProps } from '@/test/page';
import { appLayoutStub } from '@/test/stubs';
import type { ListDetailsData, ListItemEntry, ListStatisticsData } from '@/types/media';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { toast } from 'vue-sonner';

vi.mock('@/lib/http', () => import('@/test/http'));

const position = (id: number, title: string, addedAt: string): ListItemEntry =>
    listItemEntry({ id, addedAt, mediaItemId: id, media: mediaSummary({ ref: String(id), title }) });

const DUNE = position(1, 'Dune', '2026-03-02T10:00:00+00:00');
const ALIEN = position(2, 'Alien', '2026-05-20T10:00:00+00:00');
const HEAT = position(3, 'Heat', '2026-01-15T10:00:00+00:00');

const STATS: ListStatisticsData = {
    itemCount: 3,
    types: [],
    trackableCount: 0,
    completedCount: 0,
    inProgressCount: 0,
    droppedCount: 0,
    upcomingCount: 0,
    totals: [],
};

beforeEach(() => {
    useMediaTypes();
    reloadAtOnce();
});

function page(items: ListItemEntry[] = [DUNE, ALIEN, HEAT], list: ListDetailsData = listDetails()): VueWrapper {
    return mount(ListDetails, {
        props: { list, items, stats: STATS, collectionOverview: null },
        global: {
            stubs: {
                AppLayout: appLayoutStub,
                // The card's own test reads the card; here it is the title in its place.
                MediaCard: { props: ['media'], template: '<article>{{ media.title }}</article>' },
                ListStatistics: true,
                CollectionRatingsSection: true,
                PhotosSection: true,
            },
        },
    });
}

/** The titles of the cards in view, in their order: the cards of browsing, or the cards being arranged. */
const cards = (list: VueWrapper) => list.findAll('article').map((card) => card.text());
const editedCards = (list: VueWrapper) => list.findAll('[draggable]').map((card) => card.text());

/** Cards being arranged, by the title under each poster (the poster above may carry its own placeholder words). */
const titled = (...titles: string[]) => titles.map((title) => expect.stringMatching(new RegExp(`${title}$`)));

async function hideRated(list: VueWrapper): Promise<void> {
    await openFilters(list);
    const box = list.findAll('label').find((label) => label.text() === 'Hide rated');

    if (box === undefined) {
        throw new Error('No "Hide rated" box in the filter panel.');
    }

    await box.find('input').setValue(true);
}

const startEditing = (list: VueWrapper) => buttonNamed(list, 'Edit list').trigger('click');

describe('the list header', () => {
    it("names the list's author and links to them, and says who can see it", () => {
        const list = page();

        expect(list.find('a[href="/users.show/alex"]').text()).toContain('Alex');
        expect(list.text()).toContain('Private');
    });

    it('signs a collection nobody wrote with the instance', () => {
        const list = page([DUNE], listDetails({ owner: null, isPublic: true, isOwner: false }));

        expect(list.find('a[href^="/users.show"]').exists()).toBe(false);
        expect(list.text()).toContain('VideTrack');
        expect(list.text()).toContain('Public');
    });
});

describe('browsing the positions', () => {
    it('tells an empty list from one the filters emptied', async () => {
        expect(page([]).text()).toContain('This list is empty.');

        setPageProps({ userStates: { 'movie:1': userState({ rating: 8 }) } });
        const list = page([DUNE]);
        await hideRated(list);

        expect(cards(list)).toEqual([]);
        expect(list.text()).toContain('Nothing here yet.');
    });

    it('hides what the user has rated when asked', async () => {
        setPageProps({ userStates: { 'movie:2': userState({ rating: 7 }) } });
        const list = page();

        await hideRated(list);

        expect(cards(list)).toEqual(['Dune', 'Heat']);
    });

    it('spells out under each card the date it was sorted by', async () => {
        const list = page();

        await list.find('select[aria-label="Sort"]').setValue('added');

        expect(cards(list)).toEqual(['Alien', 'Dune', 'Heat']);
        expect(list.text()).toContain('May 20, 2026');
        expect(list.text()).toContain('January 15, 2026');
    });

    it('adds no line under the cards for a sort the card already shows', async () => {
        const list = page();

        await list.find('select[aria-label="Sort"]').setValue('az');

        expect(cards(list)).toEqual(['Alien', 'Dune', 'Heat']);
        expect(list.text()).not.toContain('May 20, 2026');
    });
});

describe('editing the list', () => {
    it('shows the whole list in its own order, whatever it was sorted by', async () => {
        const list = page();
        await list.find('select[aria-label="Sort"]').setValue('az');

        await startEditing(list);

        expect(editedCards(list)).toEqual(titled('Dune', 'Alien', 'Heat'));
        expect(list.find('select[aria-label="Sort"]').exists()).toBe(false);
    });

    it('removes a position', async () => {
        const list = page();
        await startEditing(list);

        await nthLabelled(list, 'Remove from list', 1).trigger('click');
        await flushPromises();

        expect(sent).toEqual([{ url: '/ui.lists.items.destroy/12/2', method: 'DELETE', body: undefined }]);
    });

    it('saves a move as the whole new order', async () => {
        const list = page();
        await startEditing(list);

        await nthLabelled(list, 'Move to bottom', 0).trigger('click');
        await flushPromises();

        expect(editedCards(list)).toEqual(titled('Alien', 'Heat', 'Dune'));
        expect(sent).toEqual([{ url: '/ui.lists.items.reorder/12', method: 'PUT', body: { item_ids: [2, 3, 1] } }]);
    });

    it('puts the order back when the server does not take the move, and says why', async () => {
        const error = vi.spyOn(toast, 'error').mockImplementation(() => 1);
        answerWith(() => refusal('This list changed elsewhere.'));
        const list = page();
        await startEditing(list);

        await nthLabelled(list, 'Move up', 2).trigger('click');
        await flushPromises();

        expect(sent).toEqual([{ url: '/ui.lists.items.reorder/12', method: 'PUT', body: { item_ids: [1, 3, 2] } }]);
        expect(editedCards(list)).toEqual(titled('Dune', 'Alien', 'Heat'));
        expect(error).toHaveBeenCalledWith('This list changed elsewhere.');
    });
});

describe('a list page', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const items = [
            listItemEntry({ id: 1, mediaItemId: 1, media: mediaSummary({ ref: '1', title: 'Dune', posterPath: '/dune.jpg', year: 2021 }) }),
            listItemEntry({
                id: 2,
                mediaItemId: 2,
                media: mediaSummary({ type: 'show', ref: '2', title: 'Severance', posterPath: '/severance.jpg' }),
            }),
            ALIEN,
        ];
        setPageProps({ userStates: { 'movie:1': userState({ watched: true, plays: 1, rating: 8 }) } });
        const wrapper = mount(ListDetails, {
            props: {
                list: listDetails({
                    description: 'Films for a slow weekend.',
                    isPublic: true,
                    backdropPath: '/backdrop.jpg',
                    posters: ['/dune.jpg', '/severance.jpg'],
                }),
                items,
                stats: {
                    ...STATS,
                    types: [
                        { type: 'movie', count: 2 },
                        { type: 'show', count: 1 },
                    ],
                    trackableCount: 3,
                    completedCount: 1,
                    inProgressCount: 1,
                },
                collectionOverview: null,
            },
            global: { stubs: { AppLayout: appLayoutStub } },
        });

        await expectAccessible(wrapper);
    });
});
