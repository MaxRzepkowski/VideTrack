import AuthLayout from '@/layouts/AuthLayout.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { mount } from '@vue/test-utils';
import { describe, it } from 'vitest';

describe('the frame around the sign-in pages', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const wrapper = mount(AuthLayout, {
            props: { title: 'Log in to your account', description: 'Enter your email and password below to log in' },
            slots: {
                default:
                    '<form><label for="email">Email address</label><input id="email" type="email" /><button type="submit">Log in</button></form>',
            },
        });

        await expectAccessible(wrapper);
    });
});
