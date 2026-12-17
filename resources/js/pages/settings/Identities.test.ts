import Identities from '@/pages/settings/Identities.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { setPageProps } from '@/test/page';
import { settingsPageStubs } from '@/test/stubs';
import type { LinkedIdentity } from '@/types/generated';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/composables/useConfirm', () => import('@/test/confirm'));

let mounted: VueWrapper | null = null;

// The dialog renders into the body, so each test takes its own away.
afterEach(() => {
    mounted?.unmount();
    mounted = null;
});

function page(identities: LinkedIdentity[] = []) {
    setPageProps({
        identityProviders: [
            { code: 'oidc', label: 'Home SSO', glyph: 'openid' },
            { code: 'github', label: 'GitHub', glyph: 'github' },
        ],
    });

    mounted = mount(Identities, {
        props: { identities },
        global: { stubs: { ...settingsPageStubs } },
        attachTo: document.body,
    });

    return mounted;
}

const connected: LinkedIdentity = { id: 7, provider: 'github', email: 'alex@example.com' };

describe('the connected accounts page', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        await expectAccessible(page([connected]));
    });

    it('lists every provider, connected or not', () => {
        const [sso, github] = page([connected]).findAll('li');

        expect(sso?.text()).toContain('Not connected');
        expect(sso?.find('button').text()).toBe('Connect');
        expect(github?.find('p').text()).toBe('Connected as alex@example.com');
        expect(github?.find('button').text()).toBe('Disconnect');
    });

    it('asks the user to confirm it is them before the trip to the provider', async () => {
        const submit = vi.spyOn(router, 'post').mockImplementation(() => undefined as never);

        await page()
            .findAll('button')
            .find((button) => button.text() === 'Connect')
            ?.trigger('click');
        await flushPromises();

        expect(document.body.querySelector('[role="dialog"]')?.textContent).toContain('Connect Home SSO?');
        const password = document.body.querySelector<HTMLInputElement>('#connect-oidc-password')!;
        password.value = 'secret';
        password.dispatchEvent(new Event('input'));
        await flushPromises();
        document.body.querySelector('[role="dialog"] form')!.dispatchEvent(new Event('submit'));

        expect(submit).toHaveBeenCalledWith('/settings.identities.connect/oidc', { password: 'secret', username: '' }, expect.anything());
    });

    it('disconnects once the user confirms', async () => {
        const remove = vi.spyOn(router, 'delete').mockImplementation(() => undefined as never);
        const wrapper = page([connected]);

        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Disconnect')
            ?.trigger('click');
        await flushPromises();

        expect(remove).toHaveBeenCalledWith('/settings.identities.destroy/7', expect.anything());
    });

    it('shows why a disconnect was refused', () => {
        setPageProps({ errors: { identity: 'This is your only way to log in, so it stays until you add another.' } });

        expect(page([connected]).text()).toContain('This is your only way to log in');
    });
});
