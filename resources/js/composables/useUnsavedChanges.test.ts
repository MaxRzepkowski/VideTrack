import { useConfirmHost } from '@/composables/useConfirm';
import { holdVisit } from '@/composables/useHistoryGuard';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { withSetup as mountWith } from '@/test/withSetup';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick, ref } from 'vue';

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

const visit = (overrides: Partial<{ method: 'get' | 'patch'; prefetch: boolean }> = {}) => ({
    method: 'get' as const,
    prefetch: false,
    url: new URL('/calendar', window.location.origin),
    only: [],
    except: [],
    preserveScroll: false,
    preserveState: false,
    replace: false,
    ...overrides,
});

// What Inertia hears of Back: it listens on the window after the guard does.
const inertia = vi.fn<(state: unknown) => void>();
const listener = (event: PopStateEvent) => inertia(event.state);

// The guard is one for the whole page, so every test unmounts what it mounted.
const mounted: VueWrapper[] = [];

function withSetup(composable: () => void): { wrapper: VueWrapper } {
    const { wrapper } = mountWith(composable);
    mounted.push(wrapper);

    return { wrapper };
}

beforeEach(() => {
    window.history.pushState({ page: { url: '/calendar' } }, '', '/calendar');
    window.history.pushState({ page: { url: '/settings/preferences' } }, '', '/settings/preferences');
    inertia.mockReset();
    window.addEventListener('popstate', listener);
});

afterEach(() => {
    useConfirmHost().answer(false);
    mounted.splice(0).forEach((wrapper) => wrapper.unmount());
    window.removeEventListener('popstate', listener);
    vi.restoreAllMocks();
});

describe('useUnsavedChanges', () => {
    it("asks in the app's own dialog before a visit leaves a dirty page, and stays when the user says no", async () => {
        const again = vi.fn();
        withSetup(() => useUnsavedChanges(() => true));

        expect(holdVisit(visit(), again)).toBe(true);
        await nextTick();

        const host = useConfirmHost();
        expect(host.pending.value?.message).toBe('You have unsaved changes. Leave this page?');
        expect(host.pending.value?.confirmLabel).toBe('Leave');

        host.answer(false);
        await flush();
        expect(again).not.toHaveBeenCalled();
    });

    it('makes the visit once the user agrees to leave, without asking twice', async () => {
        const made: boolean[] = [];
        // As Inertia does: the visit made again asks its `before` listeners on the spot.
        const again = vi.fn((): void => void made.push(holdVisit(visit(), again)));
        withSetup(() => useUnsavedChanges(() => true));

        holdVisit(visit(), again);
        useConfirmHost().answer(true);
        await flush();

        expect(again).toHaveBeenCalledOnce();
        expect(made).toEqual([false]);
    });

    it('asks before going back from a dirty draft, staying or leaving', async () => {
        withSetup(() => useUnsavedChanges(() => true));

        window.history.back();
        await nextTick();
        expect(useConfirmHost().pending.value?.message).toBe('You have unsaved changes. Leave this page?');
        expect(inertia).not.toHaveBeenCalled();

        // Staying keeps the guard: the next Back asks again.
        useConfirmHost().answer(false);
        await flush();
        window.history.back();
        await nextTick();
        expect(useConfirmHost().pending.value).not.toBeNull();

        useConfirmHost().answer(true);
        await flush();
        expect(inertia).toHaveBeenCalledOnce();
        expect(inertia).toHaveBeenCalledWith({ page: { url: '/calendar' } });
    });

    it('one guard serves a page with several drafts, and keeps guarding the one left', async () => {
        const push = vi.spyOn(window.history, 'pushState');
        withSetup(() => useUnsavedChanges(() => true));
        withSetup(() => useUnsavedChanges(() => true));
        const { wrapper } = withSetup(() => useUnsavedChanges(() => false));
        await nextTick();

        expect(push).toHaveBeenCalledOnce();

        wrapper.unmount();
        mounted.pop();
        expect(holdVisit(visit(), vi.fn())).toBe(true);
    });

    it('lets saves, prefetches and clean pages through without asking', async () => {
        const dirty = ref(true);
        withSetup(() => useUnsavedChanges(() => dirty.value));

        expect(holdVisit(visit({ method: 'patch' }), vi.fn())).toBe(false);
        expect(holdVisit(visit({ prefetch: true }), vi.fn())).toBe(false);
        dirty.value = false;
        await nextTick();
        expect(holdVisit(visit(), vi.fn())).toBe(false);
        expect(useConfirmHost().pending.value).toBeNull();
    });

    it('guards closing the tab only while dirty, and lets go on unmount', () => {
        const add = vi.spyOn(window, 'addEventListener');
        const remove = vi.spyOn(window, 'removeEventListener');
        const dirty = ref(false);
        const { wrapper } = withSetup(() => useUnsavedChanges(() => dirty.value));

        expect(add).not.toHaveBeenCalledWith('beforeunload', expect.any(Function));
        dirty.value = true;
        expect(add).toHaveBeenCalledWith('beforeunload', expect.any(Function));

        wrapper.unmount();
        mounted.pop();
        expect(remove).toHaveBeenCalledWith('beforeunload', expect.any(Function));
    });
});
