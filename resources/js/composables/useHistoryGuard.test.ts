import { holdVisit, useHistoryGuard } from '@/composables/useHistoryGuard';
import { withSetup } from '@/test/withSetup';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick, ref } from 'vue';

// What Inertia hears of Back: it listens on the window after the guard does.
const inertia = vi.fn<(state: unknown) => void>();
const listener = (event: PopStateEvent) => inertia(event.state);

const mounted: VueWrapper[] = [];

function sheet(open = true) {
    const shown = ref(open);
    const back = vi.fn(() => (shown.value = false));
    const { wrapper } = withSetup(() => useHistoryGuard(() => shown.value, { back }));
    mounted.push(wrapper);

    return { shown, back };
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

const visit = (url = '/calendar', overrides: Partial<{ method: 'get' | 'post'; prefetch: boolean; preserveScroll: boolean }> = {}) => ({
    method: 'get' as const,
    prefetch: false,
    url: new URL(url, window.location.origin),
    only: [],
    except: [],
    preserveScroll: false,
    preserveState: false,
    replace: false,
    ...overrides,
});

beforeEach(() => {
    // The page before, and the page the test is on.
    window.history.pushState({ page: { url: '/calendar' } }, '', '/calendar');
    window.history.pushState({ page: { url: '/media/movie/1' } }, '', '/media/movie/1');
    inertia.mockReset();
    window.addEventListener('popstate', listener);
});

afterEach(() => {
    mounted.splice(0).forEach((wrapper) => wrapper.unmount());
    window.removeEventListener('popstate', listener);
});

describe('useHistoryGuard', () => {
    it('back closes an open sheet and stays on the page', () => {
        const { back } = sheet();

        window.history.back();

        expect(back).toHaveBeenCalledOnce();
        expect(inertia).not.toHaveBeenCalled();
        expect(window.location.pathname).toBe('/media/movie/1');

        // The next Back leaves the page, through Inertia.
        window.history.back();

        expect(inertia).toHaveBeenCalledWith({ page: { url: '/calendar' } });
    });

    it('closing the sheet by its button removes the guard entry', async () => {
        const { shown, back } = sheet();

        shown.value = false;
        await nextTick();
        window.history.back();

        expect(back).not.toHaveBeenCalled();
        expect(inertia).toHaveBeenCalledOnce();
        expect(inertia).toHaveBeenCalledWith({ page: { url: '/calendar' } });
    });

    it("keeps what the page saved into the history while the sheet was open, once the sheet's entry is gone", async () => {
        const { shown } = sheet();
        // A reload after a write made in the sheet: Inertia saves the page into the entry on top.
        window.history.replaceState({ page: { url: '/media/movie/1', props: 'after the write' } }, '');

        shown.value = false;
        await nextTick();

        expect(window.history.state).toEqual({ page: { url: '/media/movie/1', props: 'after the write' } });
    });

    it('closes only the top one of two open dialogs per Back', () => {
        const under = sheet();
        const over = sheet();

        window.history.back();

        expect(over.back).toHaveBeenCalledOnce();
        expect(under.back).not.toHaveBeenCalled();

        window.history.back();

        expect(under.back).toHaveBeenCalledOnce();
        expect(inertia).not.toHaveBeenCalled();
    });

    it('takes a dialog closed under another off with the one above it', async () => {
        const under = sheet();
        const over = sheet();

        under.shown.value = false;
        await nextTick();
        over.shown.value = false;
        await nextTick();
        window.history.back();

        expect(inertia).toHaveBeenCalledWith({ page: { url: '/calendar' } });
    });

    it('takes a dialog closed under another off when Back closes the one above it', async () => {
        const under = sheet();
        const over = sheet();

        under.shown.value = false;
        await nextTick();
        window.history.back();

        expect(over.back).toHaveBeenCalledOnce();
        expect(inertia).not.toHaveBeenCalled();

        window.history.back();

        expect(inertia).toHaveBeenCalledWith({ page: { url: '/calendar' } });
    });

    it('lets Inertia have a jump past the page to another one', () => {
        const { back } = sheet();

        window.history.go(-2);

        expect(back).not.toHaveBeenCalled();
        expect(inertia).toHaveBeenCalledWith({ page: { url: '/calendar' } });
    });

    it('holds a visit away until the entry is off, then makes it again with its own options', async () => {
        sheet();
        const remake = vi.fn();

        expect(holdVisit(visit('/calendar', { preserveScroll: true }), remake)).toBe(true);
        await flush();

        expect(remake).toHaveBeenCalledExactlyOnceWith(
            new URL('/calendar', window.location.origin),
            expect.objectContaining({ method: 'get', preserveScroll: true, preserveState: false, replace: false }),
        );
        expect(inertia).not.toHaveBeenCalled();
        // The page's own entry is the one on top now: Back from the next page lands on it, not on a copy.
        window.history.back();
        expect(inertia).toHaveBeenCalledWith({ page: { url: '/calendar' } });
    });

    it('holds a visit to another view of the page, and lets a reload of it, prefetches and saves through', () => {
        const remake = vi.fn();

        expect(holdVisit(visit(), remake)).toBe(false);

        sheet();

        // Back brought the page back older than a write, and a dialog opened before its reload went out.
        expect(holdVisit(visit('/media/movie/1'), remake)).toBe(false);
        expect(holdVisit(visit('/calendar', { prefetch: true }), remake)).toBe(false);
        expect(holdVisit(visit('/calendar', { method: 'post' }), remake)).toBe(false);
        expect(holdVisit(visit('/media/movie/1?tab=cast'), remake)).toBe(true);
    });

    it('lets Inertia have a jump to another view of the same page', () => {
        window.history.pushState({ page: { url: '/media/movie/1?tab=cast' } }, '', '/media/movie/1?tab=cast');
        const { back } = sheet();

        window.history.go(-2);

        expect(back).not.toHaveBeenCalled();
        expect(inertia).toHaveBeenCalledWith({ page: { url: '/media/movie/1' } });
    });

    it('takes the entry off when the component goes', () => {
        const { shown, back } = sheet();
        mounted.pop()?.unmount();

        window.history.back();

        expect(shown.value).toBe(true);
        expect(back).not.toHaveBeenCalled();
        expect(inertia).toHaveBeenCalledWith({ page: { url: '/calendar' } });
    });
});
