import WebhookEndpointPanel from '@/components/settings/integrations/WebhookEndpointPanel.vue';
import { answerConfirm } from '@/test/confirm';
import { buttonNamed, buttonTexts } from '@/test/dom';
import { scrobbleSource, webhookEndpoint } from '@/test/factories';
import type { WebhookEndpointData } from '@/types/integrations';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { toast } from 'vue-sonner';

vi.mock('@/composables/useConfirm', () => import('@/test/confirm'));

const living = (overrides: Partial<WebhookEndpointData> = {}) =>
    webhookEndpoint({ label: 'Living room', url: 'https://tracker.example.com/webhooks/plex/token-of-alex', ...overrides });

function panel(data: Partial<WebhookEndpointData> = {}, canTest = true): VueWrapper {
    return mount(WebhookEndpointPanel, { props: { source: scrobbleSource({ code: 'plex', name: 'Plex', canTest }), endpoint: living(data) } });
}

describe('WebhookEndpointPanel', () => {
    it('saves the name and the server account it listens for', async () => {
        const patch = vi.spyOn(router, 'patch').mockImplementation(() => undefined);
        const wrapper = panel();

        await wrapper.find('#label-3').setValue('Bedroom');
        await wrapper.find('#username-3').setValue('alex');
        await buttonNamed(wrapper, 'Save').trigger('click');

        expect(patch).toHaveBeenCalledWith(
            '/settings.integrations.update/3',
            { label: 'Bedroom', server_username: 'alex' },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('turns the address off with the save button, and follows one turned off elsewhere', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => undefined);
        const wrapper = panel();

        await wrapper.get('input[role="switch"]').setValue(false);
        await buttonNamed(wrapper, 'Save').trigger('click');
        expect(visit).toHaveBeenCalledWith(
            '/settings.integrations.update/3',
            expect.objectContaining({ data: { label: 'Living room', server_username: '', enabled: false } }),
        );

        const elsewhere = panel();
        await elsewhere.setProps({ endpoint: living({ enabled: false }) });
        expect((elsewhere.get('input[role="switch"]').element as HTMLInputElement).checked).toBe(false);
        expect(buttonTexts(elsewhere)).not.toContain('Save');
    });

    it('says it is saved once the server took it', async () => {
        vi.spyOn(router, 'visit').mockImplementation(((_url: string, options: { onSuccess?: (page: unknown) => void }) =>
            options.onSuccess?.({ props: {} })) as never);
        const said = vi.spyOn(toast, 'success').mockImplementation(() => 1);
        const wrapper = panel();

        await wrapper.find('#label-3').setValue('Bedroom');
        await buttonNamed(wrapper, 'Save').trigger('click');
        await flushPromises();

        expect(said).toHaveBeenCalledWith('Saved.');
        expect((wrapper.find('#label-3').element as HTMLInputElement).value).toBe('Bedroom');
        expect(buttonTexts(wrapper)).not.toContain('Save');
    });

    it('takes no more letters than the server does, and says under a field what is wrong with it', async () => {
        vi.spyOn(router, 'visit').mockImplementation(((_url: string, options: { onError?: (errors: Record<string, string>) => void }) =>
            options.onError?.({ server_username: 'This account does not exist.' })) as never);
        const wrapper = mount(WebhookEndpointPanel, {
            props: { source: scrobbleSource({ labelMax: 12, usernameMax: 34 }), endpoint: living() },
            attachTo: document.body,
        });

        expect(wrapper.get('#label-3').attributes('maxlength')).toBe('12');
        expect(wrapper.get('#username-3').attributes('maxlength')).toBe('34');

        await wrapper.get('#username-3').setValue('nobody');
        await buttonNamed(wrapper, 'Save').trigger('click');
        await flushPromises();

        expect(wrapper.get('#username-3-error').text()).toBe('This account does not exist.');
        expect(wrapper.get('#username-3').attributes('aria-describedby')).toBe('username-3-error');
        wrapper.unmount();
    });

    it('puts the fields back when the changes are discarded', async () => {
        const wrapper = panel();

        await wrapper.find('#label-3').setValue('Bedroom');
        await buttonNamed(wrapper, 'Discard').trigger('click');

        expect((wrapper.find('#label-3').element as HTMLInputElement).value).toBe('Living room');
    });

    it('gives the endpoint a new address only once confirmed', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => undefined);
        const wrapper = panel();

        answerConfirm.mockResolvedValueOnce(false);
        await buttonNamed(wrapper, 'New address').trigger('click');
        await flushPromises();
        expect(post).not.toHaveBeenCalled();

        await buttonNamed(wrapper, 'New address').trigger('click');
        await flushPromises();
        expect(post).toHaveBeenCalledWith('/settings.integrations.rotate/3', {}, { preserveScroll: true });
    });

    it('disconnects only once confirmed', async () => {
        const remove = vi.spyOn(router, 'delete').mockImplementation(() => undefined);
        const wrapper = panel();

        answerConfirm.mockResolvedValueOnce(false);
        await buttonNamed(wrapper, 'Disconnect').trigger('click');
        await flushPromises();
        expect(remove).not.toHaveBeenCalled();

        await buttonNamed(wrapper, 'Disconnect').trigger('click');
        await flushPromises();
        expect(remove).toHaveBeenCalledWith('/settings.integrations.destroy/3', { preserveScroll: true });
    });

    it('sends a sample through where the source can take one, bringing back the page with its delivery', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => undefined);

        await buttonNamed(panel(), 'Send a sample through').trigger('click');

        expect(post).toHaveBeenCalledWith('/settings.integrations.test/3', {}, { preserveScroll: true, only: ['page'] });
        expect(buttonTexts(panel({}, false))).not.toContain('Send a sample through');
    });

    it('warns that a server in another container cannot reach a localhost address', () => {
        expect(panel({ loopback: true }).text()).toContain('hears localhost as itself');
        expect(panel().text()).not.toContain('hears localhost as itself');
    });

    it('says when the last delivery came, or that none has', () => {
        expect(panel().text()).toContain('Nothing has arrived yet');
        expect(panel({ lastReceivedAt: '2026-10-10T10:00:00Z' }).text()).toContain('Last delivery 2 hours ago');
    });

    it('shows why the last delivery failed', () => {
        expect(panel({ lastError: 'The server sent a payload without a title.' }).text()).toContain('The server sent a payload without a title.');
    });
});
