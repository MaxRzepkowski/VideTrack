import MenuDrawer from '@/components/header/MenuDrawer.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { screen } from '@/test/dom';
import { testPage } from '@/test/page';
import { linkStub } from '@/test/stubs';
import { flushPromises, mount } from '@vue/test-utils';
import { describe, it } from 'vitest';

describe('MenuDrawer', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        testPage.url = '/dashboard';
        const wrapper = mount(MenuDrawer, { attachTo: document.body, global: { stubs: { Link: linkStub } } });

        await wrapper.get('button[aria-label="Open menu"]').trigger('click');
        await flushPromises();

        await expectAccessible(screen().get('[role="dialog"]'));

        wrapper.unmount();
    });
});
