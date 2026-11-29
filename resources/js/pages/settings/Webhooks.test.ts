import Webhooks from '@/pages/settings/Webhooks.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { outgoingWebhookData, webhookGroups } from '@/test/factories';
import { settingsPageStubs } from '@/test/stubs';
import { mount } from '@vue/test-utils';
import { describe, it, vi } from 'vitest';

vi.mock('@/composables/useConfirm', () => import('@/test/confirm'));

describe('the webhooks page', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const webhooks = [
            outgoingWebhookData(),
            outgoingWebhookData({
                id: 4,
                label: 'n8n',
                host: 'n8n.example.com',
                events: ['activity', 'lists'],
                enabled: false,
                lastFailure: 'HTTP 500',
            }),
        ];
        const page = mount(Webhooks, {
            props: { page: { webhooks, groups: webhookGroups(), newSecret: outgoingWebhookData().newSecret, labelMax: 60, urlMax: 2048, limit: 5 } },
            global: { stubs: settingsPageStubs },
        });

        await expectAccessible(page);
    });
});
