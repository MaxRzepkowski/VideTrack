import ClearUserData from '@/components/ClearUserData.vue';
import { NOTICE_MS } from '@/lib/ui';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { screen } from '@/test/dom';
import type { VisitOptions } from '@inertiajs/core';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';

let mounted: VueWrapper | null = null;

// The dialog renders into the body, so each test takes its own away.
afterEach(() => {
    mounted?.unmount();
    mounted = null;
});

describe('clearing the data', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        mounted = mount(ClearUserData, { attachTo: document.body });

        await mounted.get('button').trigger('click');

        await expectAccessible(screen().get('[role="dialog"]'));
    });

    it('says for a moment that the data is cleared', async () => {
        vi.useFakeTimers();
        vi.spyOn(router, 'delete').mockImplementation((_url, options?: VisitOptions) => {
            options?.onSuccess?.({} as never);

            return undefined as never;
        });
        mounted = mount(ClearUserData, { attachTo: document.body });

        await mounted.get('button').trigger('click');
        await flushPromises();
        document.body.querySelector('[role="dialog"] form')!.dispatchEvent(new Event('submit'));
        await flushPromises();

        expect(mounted.text()).toContain('All data cleared');

        vi.advanceTimersByTime(NOTICE_MS);
        await flushPromises();
        vi.useRealTimers();

        expect(mounted.text()).not.toContain('All data cleared');
    });
});
