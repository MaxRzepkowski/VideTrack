import ListDetails from '@/pages/lists/ListDetails.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed, nthLabelled, openFilters } from '@/test/dom';
import { listDetails, listItemEntry, mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { answerWith, refusal, reloadAtOnce, sent } from '@/test/http';
import { setPageProps, testPage } from '@/test/page';
import { appLayoutStub } from '@/test/stubs';
import type { ListBrowse } from '@/types/generated';
import type { ListDetailsData, ListItemEntry, ListStatisticsData } from '@/types/media';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest';
import { toast } from 'vue-sonner';

vi.mock('@/lib/http', () => import('@/test/http'));

const position = (id: number, title: string, addedAt: string): ListItemEntry =>
    listItemEntry({ id, addedAt, media: mediaSummary({ ref: String(id), title }) });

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

const BROWSED: ListBrowse = {
    sort: 'order',
    dir: 'asc',
    q: null,
    type: null,
    genre: null,
    from: null,
    to: null,
    hideRated: false,
    hideCompleted: false,
    editing: false,
};

let visits: MockInstance;

beforeEach(() => {
    useMediaTypes();
    reloadAtOnce();
    testPage.url = '/users.lists.show/alex/12?sort=order';
    visits = vi.spyOn(router, 'get').mockImplementation(() => undefined);
});

interface Shown {
    filters?: Partial<ListBrowse>;
    /** Where the page stands: the second page of a longer list, say. */
    offset?: number;
    total?: number;
    itemCount?: number;
}

function page(items: ListItemEntry[] = [DUNE, ALIEN, HEAT], list: ListDetailsData = listDetails(), shown: Shown = {}): VueWrapper {
    const total = shown.total ?? items.length;

    return mount(ListDetails, {
        props: {
            list,
            items,
            pagination: { currentPage: 1 + Math.floor((shown.offset ?? 0) / 50), totalPages: Math.max(1, Math.ceil(total / 50)), total },
            offset: shown.offset ?? 0,
            itemCount: shown.itemCount ?? total,
            filters: { ...BROWSED, ...shown.filters },
            typeOptions: ['movie'],
            genreOptions: [],
            stats: STATS,
            collectionOverview: null,
            collectionParts: null,
        },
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

const startEditing = (list: VueWrapper) => buttonNamed(list, 'Edit list').trigger('click');

/** The address the page last visited, and what it asked of it. */
const lastVisit = () => visits.mock.lastCall?.slice(0, 2);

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
    it('tells an empty list from one the filters or the search emptied', () => {
        expect(page([]).text()).toContain('This list is empty.');

        const emptied = page([], listDetails(), { itemCount: 3, total: 0, filters: { hideRated: true } });

        expect(cards(emptied)).toEqual([]);
        expect(emptied.text()).toContain('Nothing matches these filters.');
        expect(page([], listDetails(), { itemCount: 3, total: 0, filters: { q: 'lost' } }).text()).toContain('No results for “lost”.');
    });

    it('asks the server for what the filter panel leaves, from the first page', async () => {
        const list = page();
        await openFilters(list);
        const box = list.findAll('label').find((label) => label.text() === 'Hide rated');

        await box?.find('input').setValue(true);

        expect(lastVisit()).toEqual(['/users.lists.show/alex/12', { sort: 'order', dir: 'asc', hide_rated: '1' }]);
    });

    it('starts a new sort in its own direction', async () => {
        const list = page(undefined, undefined, { filters: { sort: 'az', dir: 'desc', q: 'alien' } });

        await list.find('select[aria-label="Sort"]').setValue('added');

        expect(lastVisit()).toEqual(['/users.lists.show/alex/12', { sort: 'added', q: 'alien' }]);
    });

    it('spells out under each card the date it was sorted by', () => {
        const list = page([ALIEN, DUNE, HEAT], undefined, { filters: { sort: 'added', dir: 'desc' } });

        expect(cards(list)).toEqual(['Alien', 'Dune', 'Heat']);
        expect(list.text()).toContain('May 20, 2026');
        expect(list.text()).toContain('January 15, 2026');
    });

    it('adds no line under the cards for a sort the card already shows', () => {
        const list = page([ALIEN, DUNE, HEAT], undefined, { filters: { sort: 'az' } });

        expect(list.text()).not.toContain('May 20, 2026');
    });
});

describe('editing the list', () => {
    it('asks for the whole list in its own order, keeping the controls for when it ends', async () => {
        const list = page(undefined, undefined, { filters: { sort: 'az', q: 'alien' } });

        await startEditing(list);

        expect(lastVisit()).toEqual(['/users.lists.show/alex/12', { sort: 'az', dir: 'asc', q: 'alien', edit: '1' }]);
    });

    it('steps the sort and the search aside while it lasts', () => {
        const list = page(undefined, undefined, { filters: { editing: true } });

        expect(editedCards(list)).toEqual(titled('Dune', 'Alien', 'Heat'));
        expect(list.find('select[aria-label="Sort"]').exists()).toBe(false);
    });

    it('removes a position by a button named with its title', async () => {
        const list = page(undefined, undefined, { filters: { editing: true } });

        await nthLabelled(list, 'Remove from list: Alien', 0).trigger('click');
        await flushPromises();

        expect(sent).toEqual([{ url: '/ui.lists.items.destroy/12/2', method: 'DELETE', body: undefined }]);
    });

    it('moves a card to its place in the whole list, past the edge of the page too', async () => {
        // The second page of a list of 103.
        const list = page(undefined, undefined, { filters: { editing: true }, offset: 50, total: 103 });

        await nthLabelled(list, 'Move to bottom', 0).trigger('click');
        await nthLabelled(list, 'Move up', 0).trigger('click');
        await flushPromises();

        expect(sent).toEqual([
            { url: '/ui.lists.items.move/12/1', method: 'PUT', body: { position: 103 } },
            { url: '/ui.lists.items.move/12/1', method: 'PUT', body: { position: 50 } },
        ]);
    });

    it('keeps the grid as the server has it when the move does not stick, and says why', async () => {
        const error = vi.spyOn(toast, 'error').mockImplementation(() => 1);
        answerWith(() => refusal('This list changed elsewhere.'));
        const list = page(undefined, undefined, { filters: { editing: true } });

        await nthLabelled(list, 'Move up', 2).trigger('click');
        await flushPromises();

        expect(sent).toEqual([{ url: '/ui.lists.items.move/12/3', method: 'PUT', body: { position: 2 } }]);
        expect(editedCards(list)).toEqual(titled('Dune', 'Alien', 'Heat'));
        expect(error).toHaveBeenCalledWith('This list changed elsewhere.');
    });
});

describe('a list page', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const items = [
            listItemEntry({ id: 1, media: mediaSummary({ ref: '1', title: 'Dune', posterPath: '/dune.jpg', year: 2021 }) }),
            listItemEntry({
                id: 2,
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
                pagination: { currentPage: 1, totalPages: 1, total: items.length },
                offset: 0,
                itemCount: items.length,
                filters: BROWSED,
                typeOptions: ['movie', 'show'],
                genreOptions: ['Drama'],
                collectionParts: null,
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
