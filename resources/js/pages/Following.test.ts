import Following from '@/pages/Following.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { openFilters } from '@/test/dom';
import { mediaSummary, useMediaTypes } from '@/test/factories';
import { reloadAtOnce, sent } from '@/test/http';
import { appLayoutStub } from '@/test/stubs';
import type { FollowEntry } from '@/types/generated';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/http', () => import('@/test/http'));

let visits: { url: string; data: unknown }[] = [];

beforeEach(() => {
    useMediaTypes();
    visits = [];
    vi.spyOn(router, 'get').mockImplementation(((url: string, data: unknown) => visits.push({ url, data })) as never);
    reloadAtOnce();
});

const entry = (kind: FollowEntry['kind'], media: Parameters<typeof mediaSummary>[0], personName: string | null = null): FollowEntry => ({
    kind,
    media: mediaSummary(media),
    personName,
});

type PageProps = InstanceType<typeof Following>['$props'];

function page(entries: FollowEntry[], props: Partial<PageProps> = {}): VueWrapper {
    return mount(Following, {
        props: {
            entries,
            types: [],
            activeType: null,
            kinds: [
                { kind: 'manual', count: 3 },
                { kind: 'via', count: 2 },
            ],
            activeKind: null,
            pagination: { currentPage: 1, totalPages: 1, total: entries.length },
            userStates: {},
            creatorStates: {},
            ...props,
        },
        global: {
            stubs: {
                AppLayout: appLayoutStub,
                // The cards have tests of their own; here only the row's action matters.
                MediaCard: true,
                CreatorCard: true,
                CollectionCard: true,
            },
        },
    });
}

/** Presses the action under the one card on the page and lets its write go out. */
async function pressAction(followed: FollowEntry): Promise<string> {
    const button = page([followed]).findAll('button').at(-1)!;
    const label = button.text();
    await button.trigger('click');
    await flushPromises();

    return label;
}

describe('the action under a followed card', () => {
    it('asks for the filters again too, as the server drops one whose last entry has gone', async () => {
        await pressAction(entry('muted', { type: 'movie', ref: '9' }));

        expect(router.reload).toHaveBeenCalledWith(
            expect.objectContaining({ only: expect.arrayContaining(['entries', 'activeKind', 'activeType']) as unknown }),
        );
    });

    it('stops following a title followed by hand', async () => {
        expect(await pressAction(entry('manual', { type: 'show', ref: '7' }))).toBe('Stop following');
        expect(sent).toEqual([{ url: '/ui.media.follow.update/show/7', method: 'PUT', body: { mode: null } }]);
    });

    it("mutes a title followed through a person, so the next morning's sweep does not bring it back", async () => {
        expect(await pressAction(entry('via', { type: 'movie', ref: '8' }, 'Denis Villeneuve'))).toBe('Mute');
        expect(sent).toEqual([{ url: '/ui.media.follow.update/movie/8', method: 'PUT', body: { mode: 'mute' } }]);
    });

    it('unmutes a muted title back to what the settings say', async () => {
        expect(await pressAction(entry('muted', { type: 'movie', ref: '9' }))).toBe('Unmute');
        expect(sent).toEqual([{ url: '/ui.media.follow.update/movie/9', method: 'PUT', body: { mode: null } }]);
    });

    it('dims only the picture of a muted entry, keeping its name and action readable', () => {
        const wrapper = page([entry('muted', { type: 'movie', ref: '9' }), entry('manual', { type: 'show', ref: '7' })]);
        const [muted, followed] = wrapper.findAll('[data-results] > * > div > div:first-child');

        expect(muted!.classes()).toEqual(['[&_[data-poster]]:opacity-60']);
        expect(followed!.classes()).toEqual([]);
    });

    it('names each action with the title it acts on, so a list of buttons tells them apart', () => {
        const button = page([entry('manual', { type: 'show', ref: '7', title: 'Severance' })])
            .findAll('button')
            .at(-1)!;

        expect(button.attributes('aria-label')).toBe('Stop following: Severance');
    });

    it('stops following a person', async () => {
        await pressAction(entry('person', { type: 'person', ref: '137427' }));

        expect(sent).toEqual([{ url: '/ui.people.follow.update/tmdb/137427', method: 'PUT', body: { mode: null } }]);
    });

    it('stops following a network as a network, not as a company', async () => {
        await pressAction(entry('company', { type: 'company', ref: '49', extra: { kind: 'network' } }));

        expect(sent).toEqual([{ url: '/ui.networks.follow.update/tmdb/49', method: 'PUT', body: { mode: null } }]);
    });

    it("clears a collection's bell, muted or not", async () => {
        await pressAction(entry('muted', { type: 'collection', ref: '119' }));

        expect(sent).toEqual([{ url: '/ui.collections.follow.update/tmdb/119', method: 'PUT', body: { mode: null } }]);
    });
});

describe('the filters', () => {
    it('are a visit, and start from the first page', async () => {
        const following = page([entry('manual', { type: 'show', ref: '7' })], {
            pagination: { currentPage: 3, totalPages: 4, total: 80 },
            activeType: 'show',
        });

        await openFilters(following);
        await following.find('select').setValue('via');

        expect(visits).toEqual([{ url: '/follows.index', data: { type: 'show', kind: 'via' } }]);
    });

    it('name each kind with how many rows it holds', async () => {
        const following = page([]);

        await openFilters(following);

        expect(
            following
                .find('select')
                .findAll('option')
                .map((option) => option.text()),
        ).toEqual(['All kinds', 'Followed manually (3)', 'Via followed people or companies (2)']);
    });
});

it('points to the bell while nothing is followed', () => {
    expect(page([]).text()).toContain('Nothing followed yet. Use the bell on a title or person page.');
});

describe('the following page', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const following = mount(Following, {
            props: {
                entries: [
                    entry('manual', { type: 'show', ref: '7', title: 'Severance', posterPath: '/poster.jpg' }),
                    entry('via', { type: 'movie', ref: '8', title: 'Dune' }, 'Denis Villeneuve'),
                    entry('person', { type: 'person', ref: '137427', title: 'Denis Villeneuve' }),
                    entry('company', { type: 'company', ref: '49', title: 'HBO', extra: { kind: 'network' } }),
                    entry('muted', { type: 'collection', ref: '119', title: 'The Lord of the Rings Collection' }),
                ],
                types: [
                    { type: 'show', count: 1 },
                    { type: 'movie', count: 1 },
                ],
                activeType: null,
                kinds: [
                    { kind: 'manual', count: 3 },
                    { kind: 'via', count: 2 },
                ],
                activeKind: null,
                pagination: { currentPage: 1, totalPages: 2, total: 30 },
                userStates: {},
                creatorStates: {},
            },
            global: { stubs: { AppLayout: appLayoutStub } },
        });

        await openFilters(following);

        await expectAccessible(following);
    });
});
