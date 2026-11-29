import ClearUserData from '@/components/ClearUserData.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { screen } from '@/test/dom';
import { mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, describe, it } from 'vitest';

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
});
