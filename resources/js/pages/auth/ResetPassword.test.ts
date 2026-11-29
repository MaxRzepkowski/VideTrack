import ResetPassword from '@/pages/auth/ResetPassword.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { mount } from '@vue/test-utils';
import { describe, it } from 'vitest';

describe('the new password page', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        await expectAccessible(mount(ResetPassword, { props: { token: 'token-of-alex', email: 'alex@example.com' } }));
    });
});
