import SettingsLayout from '@/layouts/settings/Layout.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { testPage } from '@/test/page';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { nextTick } from 'vue';

describe('settings Layout', () => {
    it('marks the page being shown as the current one, following the visit', async () => {
        testPage.url = '/settings.preferences.edit?tab=1';
        const wrapper = mount(SettingsLayout);

        const current = () => wrapper.findAll('a[aria-current="page"]').map((link) => link.text());

        expect(current()).toEqual(['Preferences']);

        testPage.url = '/settings.tracking.edit';
        await nextTick();

        expect(current()).toEqual(['Tracking']);
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        testPage.url = '/settings.preferences.edit';
        const wrapper = mount(SettingsLayout, {
            slots: { default: '<h2>Preferences</h2><label for="language">Language</label><select id="language"><option>English</option></select>' },
        });

        await expectAccessible(wrapper);
    });
});
