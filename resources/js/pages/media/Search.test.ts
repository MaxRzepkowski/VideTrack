import Search from '@/pages/media/Search.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { mediaSummary, useMediaTypes } from '@/test/factories';
import { appLayoutStub } from '@/test/stubs';
import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const SCOPES = [
    { key: 'tmdb', types: ['show', 'movie'] },
    { key: 'igdb', types: ['game'] },
    { key: 'person', types: ['person'] },
];

function page(query = '') {
    return mount(Search, {
        props: { query, scope: 'tmdb', scopes: SCOPES, results: null, unavailable: false },
        attachTo: document.body,
        global: { stubs: { AppLayout: appLayoutStub } },
    });
}

beforeEach(() => {
    useMediaTypes();
    vi.spyOn(router, 'get').mockImplementation(() => undefined);
});

// Typing schedules a debounced search. On the real clock it can fire after the test ends, once the router is no
// longer mocked; on the test's clock it fires only when the test moves the clock, and never after.
function holdSearchTimers(): void {
    vi.useFakeTimers({ now: Date.now(), toFake: ['Date', 'setTimeout', 'clearTimeout'] });
}

describe('Search', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const results = [
            mediaSummary({ ref: '603', title: 'The Matrix', year: 1999, posterPath: '/matrix.jpg', communityRating: 8.2 }),
            mediaSummary({ type: 'show', ref: '1399', title: 'Game of Thrones', year: 2011 }),
            mediaSummary({
                type: 'person',
                ref: '6384',
                title: 'Keanu Reeves',
                posterPath: '/keanu.jpg',
                year: null,
                extra: { knownForDepartment: 'acting', knownFor: ['The Matrix'] },
            }),
            mediaSummary({ type: 'company', ref: '49', title: 'HBO', year: null, extra: { kind: 'network' } }),
            mediaSummary({
                type: 'collection',
                ref: '2344',
                title: 'The Matrix Collection',
                year: null,
                posterPath: '/saga.jpg',
                extra: { itemCount: 4 },
            }),
        ];
        const wrapper = mount(Search, {
            props: { query: 'matrix', scope: 'tmdb', scopes: SCOPES, results, unavailable: false },
            global: { stubs: { AppLayout: appLayoutStub } },
        });

        await expectAccessible(wrapper);
    });

    it('drops a search still waiting when the reader has left the page', async () => {
        holdSearchTimers();
        const wrapper = page();

        await wrapper.find('input').setValue('dune 2');
        wrapper.unmount();
        vi.advanceTimersByTime(1000);

        expect(router.get).not.toHaveBeenCalled();
    });

    it('says what a search came to, for a screen reader', () => {
        const status = (results: ReturnType<typeof mediaSummary>[] | null) =>
            mount(Search, {
                props: { query: 'dune', scope: 'tmdb', scopes: SCOPES, results, unavailable: false },
                global: { stubs: { AppLayout: appLayoutStub } },
            })
                .find('[role="status"]')
                .text();

        expect(status([mediaSummary(), mediaSummary({ ref: '2' })])).toBe('2 results');
        expect(status([])).toBe('No results for “dune”.');
        expect(status(null)).toBe('');
    });

    it('takes the cursor as it opens', () => {
        const wrapper = page();

        expect(document.activeElement).toBe(wrapper.find('input').element);

        wrapper.unmount();
    });

    it('offers each scope as a button named by its kinds, a scope of two kinds wearing two glyphs', () => {
        const wrapper = page();
        const buttons = wrapper.findAll('[role=group] button');

        expect(buttons.map((button) => button.text())).toEqual(['Shows and movies', 'Games', 'People']);
        expect(buttons[0]!.attributes('aria-pressed')).toBe('true');
        expect(buttons[1]!.attributes('aria-pressed')).toBe('false');
        expect(buttons[0]!.findAll('svg')).toHaveLength(2);

        wrapper.unmount();
    });

    it('switches the scope on a click, searching again only when there is something to search', async () => {
        holdSearchTimers();
        const wrapper = page();

        await wrapper.findAll('[role=group] button')[1]!.trigger('click');

        expect(wrapper.findAll('[role=group] button')[1]!.attributes('aria-pressed')).toBe('true');
        expect(router.get).not.toHaveBeenCalled();

        await wrapper.find('input').setValue('hollow');
        await wrapper.findAll('[role=group] button')[0]!.trigger('click');

        expect(router.get).toHaveBeenCalledWith('/search', { q: 'hollow', scope: 'tmdb' }, expect.anything());
        vi.runOnlyPendingTimers();
        expect(router.get).toHaveBeenCalledTimes(1);

        wrapper.unmount();
    });

    it('cancels the pending search even if the input was cleared before changing scope', async () => {
        holdSearchTimers();
        const wrapper = page();
        await wrapper.find('input').setValue('movie');
        await wrapper.find('input').setValue('');
        await wrapper.get('[role=group] button:nth-child(2)').trigger('click');
        vi.runOnlyPendingTimers();
        expect(router.get).not.toHaveBeenCalled();

        wrapper.unmount();
    });

    it('clears previous results once when changing scope with an empty input', async () => {
        holdSearchTimers();
        const wrapper = page('movie');
        await wrapper.find('input').setValue('');
        await wrapper.get('[role=group] button:nth-child(2)').trigger('click');
        vi.runOnlyPendingTimers();
        expect(router.get).toHaveBeenCalledTimes(1);
        expect(router.get).toHaveBeenCalledWith('/search', { scope: 'igdb' }, expect.anything());

        wrapper.unmount();
    });

    it('clears the box with its button and with Esc, and offers to clear only when there is text', async () => {
        holdSearchTimers();
        const wrapper = page('hollow');
        const input = wrapper.find('input');
        const clear = () => wrapper.find('button[aria-label="Clear search"]');

        await clear().trigger('click');

        expect((input.element as HTMLInputElement).value).toBe('');
        expect(clear().exists()).toBe(false);

        await input.setValue('knight');
        await input.trigger('keydown', { key: 'Escape' });

        expect((input.element as HTMLInputElement).value).toBe('');

        wrapper.unmount();
    });
});
