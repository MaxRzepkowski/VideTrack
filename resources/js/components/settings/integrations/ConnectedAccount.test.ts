import ConnectedAccount from '@/components/settings/integrations/ConnectedAccount.vue';
import { answerConfirm } from '@/test/confirm';
import { buttonNamed, buttonTexts } from '@/test/dom';
import { connectDef, connectionCard } from '@/test/factories';
import type { ConnectionCard } from '@/types/integrations';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { toast } from 'vue-sonner';

vi.mock('@/composables/useConfirm', () => import('@/test/confirm'));

const account = (connection: Partial<ConnectionCard> = {}) =>
    mount(ConnectedAccount, { props: { connect: connectDef(), connection: connectionCard(connection) } });

const importsByItself = (wrapper: ReturnType<typeof account>) => (wrapper.get('input[role="switch"]').element as HTMLInputElement).checked;

describe('ConnectedAccount', () => {
    it('names the account, or the service that gave none, and why its last import failed', () => {
        expect(account().text()).toContain('alex');
        expect(account({ account: null }).text()).toContain('Tracearr');
        expect(account({ lastError: 'The service refused the key.' }).text()).toContain('The service refused the key.');
    });

    it('changes the automatic import only with the save button', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => undefined);
        const wrapper = account();
        expect(buttonTexts(wrapper)).not.toContain('Save');

        await wrapper.get('input[role="switch"]').setValue(true);
        expect(visit).not.toHaveBeenCalled();

        await buttonNamed(wrapper, 'Save').trigger('click');
        expect(visit).toHaveBeenCalledWith(
            '/settings.connections.update/7',
            expect.objectContaining({ method: 'patch', data: { auto_import: true }, preserveScroll: true }),
        );
    });

    it('says it is saved, and has nothing more to save', async () => {
        vi.spyOn(router, 'visit').mockImplementation(((_url: string, options: { onSuccess?: (page: unknown) => void }) =>
            options.onSuccess?.({ props: {} })) as never);
        const said = vi.spyOn(toast, 'success').mockImplementation(() => 1);
        const wrapper = account();

        await wrapper.get('input[role="switch"]').setValue(true);
        await buttonNamed(wrapper, 'Save').trigger('click');
        await flushPromises();

        expect(said).toHaveBeenCalledWith('Saved.');
        expect(importsByItself(wrapper)).toBe(true);
        expect(buttonTexts(wrapper)).not.toContain('Save');
    });

    it('holds the switch still while it saves', async () => {
        vi.spyOn(router, 'visit').mockImplementation(((_url: string, options: { onStart?: (visit: unknown) => void }) =>
            options.onStart?.({})) as never);
        const wrapper = account();
        await wrapper.get('input[role="switch"]').setValue(true);

        await buttonNamed(wrapper, 'Save').trigger('click');

        expect(wrapper.get('fieldset').attributes('disabled')).toBeDefined();
    });

    it('puts the switch back when the change is discarded', async () => {
        const wrapper = account();

        await wrapper.get('input[role="switch"]').setValue(true);
        await buttonNamed(wrapper, 'Discard').trigger('click');

        expect(importsByItself(wrapper)).toBe(false);
        expect(buttonTexts(wrapper)).not.toContain('Save');
    });

    it('keeps the account unless letting it go is confirmed', async () => {
        const destroy = vi.spyOn(router, 'delete').mockImplementation(() => undefined);
        answerConfirm.mockResolvedValueOnce(false);

        await buttonNamed(account(), 'Disconnect').trigger('click');
        await flushPromises();

        expect(destroy).not.toHaveBeenCalled();
    });

    it('follows the server when the page comes back with another answer', async () => {
        const wrapper = account();

        await wrapper.setProps({ connection: connectionCard({ autoImport: true }) });

        expect(importsByItself(wrapper)).toBe(true);
        expect(buttonTexts(wrapper)).not.toContain('Save');
    });
});
