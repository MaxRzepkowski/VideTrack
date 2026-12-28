import ForgotPassword from '@/pages/auth/ForgotPassword.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

describe('the forgotten password page', () => {
    it('directs people to the administrator when the server sends no mail', () => {
        const page = mount(ForgotPassword, { props: { sendsMail: false, status: 'We have emailed your password reset link.' } });

        expect(page.text()).toContain('To regain access, contact your administrator.');
        expect(page.text()).not.toContain('server log');
        expect(page.text()).not.toContain('password reset link');
        expect(page.find('form').exists()).toBe(false);
        expect(page.find(`a[href="${route('login')}"]`).exists()).toBe(true);
    });

    it('offers email recovery when the server sends mail', () => {
        const page = mount(ForgotPassword, { props: { sendsMail: true } });

        expect(page.find('form input[type="email"]').exists()).toBe(true);
        expect(page.get('form button').text()).toBe('Email password reset link');
        expect(page.text()).not.toContain('contact your administrator');
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        await expectAccessible(mount(ForgotPassword, { props: { status: 'We have emailed your password reset link.', sendsMail: true } }));
    });
});
