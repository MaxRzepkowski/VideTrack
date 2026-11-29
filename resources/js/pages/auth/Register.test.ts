import Register from '@/pages/auth/Register.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { mount } from '@vue/test-utils';
import { describe, it } from 'vitest';

describe('the sign-up page', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        await expectAccessible(mount(Register));
    });
});
