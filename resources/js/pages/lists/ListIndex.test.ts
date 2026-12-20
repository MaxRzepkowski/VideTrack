import ListCardFooter from '@/components/lists/ListCardFooter.vue';
import ListIndex from '@/pages/lists/ListIndex.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed, buttonTexts, nthLabelled, screen } from '@/test/dom';
import { profile } from '@/test/factories';
import { answerWith, refusal, reloadAtOnce, sent } from '@/test/http';
import { appLayoutStub } from '@/test/stubs';
import type { ListOverview } from '@/types/media';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { toast } from 'vue-sonner';

vi.mock('@/lib/http', () => import('@/test/http'));

function list(overrides: Partial<ListOverview>): ListOverview {
    return {
        id: 1,
        title: 'List',
        systemKey: null,
        displayTitle: 'List',
        isPublic: false,
        itemCount: 0,
        createdAt: '2026-01-01T00:00:00+00:00',
        posterPaths: [],
        ...overrides,
    };
}

// The backlog leads the index; the custom lists follow in the order the user gave them.
const BACKLOG = list({ id: 1, title: null, systemKey: 'watchlist', displayTitle: 'Backlog', itemCount: 4, createdAt: '2025-06-01T00:00:00+00:00' });
const WEEKEND = list({ id: 2, title: 'Weekend', displayTitle: 'Weekend', itemCount: 9, createdAt: '2026-03-01T00:00:00+00:00' });
const ANIME = list({ id: 3, title: 'Anime', displayTitle: 'Anime', itemCount: 2, createdAt: '2026-05-01T00:00:00+00:00' });
const CLASSICS = list({ id: 4, title: 'Classics', displayTitle: 'Classics', itemCount: 5, createdAt: '2025-09-01T00:00:00+00:00' });

type PageProps = InstanceType<typeof ListIndex>['$props'];

let wrapper: VueWrapper | null = null;
let visits: string[] = [];

beforeEach(() => {
    visits = [];
    reloadAtOnce();
    vi.spyOn(router, 'visit').mockImplementation(((url: string) => visits.push(url)) as never);
});

// The dialog renders into the body, so each test takes its own away.
afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
});

function page(lists: ListOverview[] = [BACKLOG, WEEKEND, ANIME, CLASSICS], props: Partial<PageProps> = {}): VueWrapper {
    wrapper = mount(ListIndex, {
        props: { lists, owner: 'alex', profile: profile({ username: 'alex' }), isOwner: true, ...props },
        global: { stubs: { AppLayout: appLayoutStub, UserHeader: true } },
        attachTo: document.body,
    });

    return wrapper;
}

/** The names on the cards, in the order the page shows them. */
const shown = (page: VueWrapper) => page.findAllComponents(ListCardFooter).map((card) => card.props('title'));

describe('sorting the lists', () => {
    it('shows them in the order the user gave them, the backlog first', () => {
        expect(shown(page())).toEqual(['Backlog', 'Weekend', 'Anime', 'Classics']);
    });

    it('sorts A–Z by the name the card shows, ascending', async () => {
        const index = page([WEEKEND, list({ ...BACKLOG, title: 'watchlist' }), ANIME]);

        await index.find('select').setValue('az');

        expect(shown(index)).toEqual(['Anime', 'Backlog', 'Weekend']);
    });

    it('puts the biggest list first, and the smallest once the direction flips', async () => {
        const index = page();

        await index.find('select').setValue('count');
        expect(shown(index)).toEqual(['Weekend', 'Classics', 'Backlog', 'Anime']);

        await index.find('[aria-label="Descending"]').trigger('click');
        expect(shown(index)).toEqual(['Anime', 'Backlog', 'Classics', 'Weekend']);
    });

    it('puts the newest list first when sorted by date added', async () => {
        const index = page();

        await index.find('select').setValue('added');

        expect(shown(index)).toEqual(['Anime', 'Weekend', 'Classics', 'Backlog']);
    });

    it('links every card to the list under its owner', () => {
        expect(
            page()
                .findAll('a')
                .map((link) => link.attributes('href')),
        ).toEqual(['/users.lists.show/alex/1', '/users.lists.show/alex/2', '/users.lists.show/alex/3', '/users.lists.show/alex/4']);
    });
});

describe('reordering the lists', () => {
    async function editing(): Promise<VueWrapper> {
        const index = page();
        await buttonNamed(index, 'Reorder').trigger('click');

        return index;
    }

    it('goes back to the manual order when editing starts', async () => {
        const index = page();
        await index.find('select').setValue('az');

        await buttonNamed(index, 'Reorder').trigger('click');

        expect(shown(index)).toEqual(['Backlog', 'Weekend', 'Anime', 'Classics']);
        expect(index.find('select').exists()).toBe(false);
        expect(index.find('a').exists()).toBe(false);
    });

    it('keeps the backlog out of reach: no move buttons on it, and the top is the first custom list', async () => {
        const index = await editing();

        const [backlog, weekend] = index.findAll('[draggable]');

        expect(backlog?.attributes('draggable')).toBe('false');
        expect(backlog?.find('[aria-label="Move to top"]').exists()).toBe(false);
        expect(weekend?.find('[aria-label="Move to top"]').attributes('aria-disabled')).toBe('true');
    });

    it('saves the new order of the custom lists alone, the backlog staying where it is', async () => {
        const index = await editing();

        await nthLabelled(index, 'Move to top', 2).trigger('click');
        await flushPromises();

        expect(shown(index)).toEqual(['Backlog', 'Classics', 'Weekend', 'Anime']);
        expect(sent).toEqual([{ url: '/ui.lists.reorder', method: 'PUT', body: { list_ids: [4, 2, 3] } }]);
    });

    it('puts the order back when the server does not take the move, and says why', async () => {
        const error = vi.spyOn(toast, 'error').mockImplementation(() => 1);
        answerWith(() => refusal('These lists changed elsewhere.'));
        const index = await editing();

        await nthLabelled(index, 'Move down', 0).trigger('click');
        await flushPromises();

        expect(sent).toEqual([{ url: '/ui.lists.reorder', method: 'PUT', body: { list_ids: [3, 2, 4] } }]);
        expect(shown(index)).toEqual(['Backlog', 'Weekend', 'Anime', 'Classics']);
        expect(error).toHaveBeenCalledWith('These lists changed elsewhere.');
    });

    it('offers no reordering with a single list beside the backlog', () => {
        expect(buttonTexts(page([BACKLOG, WEEKEND]))).not.toContain('Reorder');
    });
});

describe("someone else's lists", () => {
    it('lead to their lists under them, and offer neither a new list nor reordering', () => {
        const index = page([BACKLOG, WEEKEND, ANIME], {
            owner: 'sam',
            isOwner: false,
            profile: profile({ id: 2, name: 'Sam', username: 'sam' }),
        });

        expect(index.findAll('a').map((link) => link.attributes('href'))).toEqual([
            '/users.lists.show/sam/1',
            '/users.lists.show/sam/2',
            '/users.lists.show/sam/3',
        ]);
        expect(buttonTexts(index)).not.toContain('New list');
        expect(buttonTexts(index)).not.toContain('Reorder');
    });
});

describe('making a list', () => {
    async function openForm(): Promise<void> {
        await buttonNamed(page(), 'New list').trigger('click');
        await flushPromises();
    }

    it('cannot be sent without a name', async () => {
        await openForm();
        await screen().find('#new-list-title').setValue('   ');

        expect(screen().find('button[type="submit"]').attributes('disabled')).toBeDefined();
    });

    it('sends the name without the spaces around it and opens the new list', async () => {
        answerWith(() => new Response(JSON.stringify({ data: { id: 12 } }), { status: 201 }));
        await openForm();

        await screen().find('#new-list-title').setValue('  Rainy days ');
        await screen().find('form').trigger('submit');
        await flushPromises();

        expect(sent).toEqual([{ url: '/ui.lists.store', method: 'POST', body: { title: 'Rainy days' } }]);
        expect(visits).toEqual(['/users.lists.show/alex/12']);
    });
});

describe('the lists page', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const posters = ['/a.jpg', '/b.jpg', '/c.jpg'].map((path) => ({ path, logo: false }));

        await expectAccessible(page([{ ...BACKLOG, posterPaths: posters }, { ...WEEKEND, isPublic: true, posterPaths: posters }, ANIME]));
    });
});
