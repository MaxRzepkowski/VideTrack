import DangerZone from '@/pages/settings/DangerZone.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { settingsPageStubs } from '@/test/stubs';
import { mount } from '@vue/test-utils';
import { describe, it } from 'vitest';

describe('the danger zone page', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        await expectAccessible(mount(DangerZone, { global: { stubs: settingsPageStubs } }));
    });
});
