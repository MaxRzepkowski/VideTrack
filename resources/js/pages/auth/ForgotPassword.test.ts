import ForgotPassword from '@/pages/auth/ForgotPassword.vue';
import { expectAccessible } from '@/test/axe';
import { mount } from '@vue/test-utils';
import { describe, it } from 'vitest';

describe('the forgotten password page', () => {
    it('has nothing axe finds wrong', async () => {
        await expectAccessible(mount(ForgotPassword, { props: { status: 'We have emailed your password reset link.', sendsMail: true } }));
    });
});
