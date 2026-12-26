import WebhookSourceCard from '@/components/settings/integrations/WebhookSourceCard.vue';
import { scrobbleSource, webhookEndpoint } from '@/test/factories';
import type { ScrobbleSourceData } from '@/types/integrations';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';

const source = (endpoints: number, endpointLimit = 3): ScrobbleSourceData =>
    scrobbleSource({
        endpointLimit,
        endpoints: Array.from({ length: endpoints }, (_, index) =>
            webhookEndpoint({ id: index + 1, url: `https://example.test/hooks/${index + 1}` }),
        ),
    });

const mountCard = (data: ScrobbleSourceData) =>
    mount(WebhookSourceCard, { props: { source: data }, global: { stubs: { WebhookEndpointPanel: true } } });

describe('WebhookSourceCard', () => {
    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it('offers to connect a server not connected yet, and asks for its first address', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => undefined);
        const card = mountCard(source(0));

        await card.find('button').trigger('click');

        expect(card.find('button').text()).toBe('Connect');
        expect(visit).toHaveBeenCalledWith(
            '/settings.integrations.store/jellyfin',
            expect.objectContaining({ method: 'post', preserveScroll: true }),
        );
    });

    it('asks once, however fast it is clicked', async () => {
        const visit = vi
            .spyOn(router, 'visit')
            .mockImplementation(((_url: string, options: { onStart?: (visit: unknown) => void }) => options.onStart?.({})) as never);
        const connect = mountCard(source(0)).find('button');

        await connect.trigger('click');
        await connect.trigger('click');

        expect(connect.attributes('aria-busy')).toBe('true');
        expect(visit).toHaveBeenCalledTimes(1);
    });

    it('says copied only beside the step that was', async () => {
        vi.stubGlobal('navigator', { clipboard: { writeText: vi.fn().mockResolvedValue(undefined) } });
        const card = mountCard({
            ...source(1),
            instructions: [
                { title: 'Say that it is JSON', body: 'Add a header.', code: 'application/json' },
                { title: 'Paste the template', body: 'Replace what is there.', code: '{\n}' },
            ],
        });
        await card
            .findAll('button')
            .find((button) => button.text() === 'How to set it up')!
            .trigger('click');
        const copies = card.findAll('button').filter((button) => button.text() === 'Copy');
        expect(copies).toHaveLength(2);

        await copies[1]!.trigger('click');
        await flushPromises();

        expect(copies.map((button) => button.text())).toEqual(['Copy', 'Copied']);
    });

    it('offers another address below the limit', () => {
        expect(mountCard(source(2)).find('button').text()).toBe('Add another address');
    });

    it('says how many addresses one server takes once they are all in use, instead of offering another', () => {
        const card = mountCard(source(3));

        expect(card.findAll('button')).toHaveLength(0);
        expect(card.text()).toContain('Up to 3 addresses for one server.');
    });
});
