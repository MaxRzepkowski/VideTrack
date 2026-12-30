import Channels from '@/pages/settings/Channels.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { channelData, channelKind, credentialField } from '@/test/factories';
import { settingsPageStubs } from '@/test/stubs';
import type { ChannelData } from '@/types/generated';
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

const kinds = [channelKind()];

const channel = channelData({ id: 1, label: 'Friends' });

function mountPage(channels: ChannelData[]) {
    return mount(Channels, {
        props: { page: { channels, kinds, labelMax: 60, digestHour: 8, defaultMode: 'digest', push: null } },
        global: {
            stubs: {
                ...settingsPageStubs,
                ChannelPanel: {
                    props: ['channel', 'kind'],
                    template: '<div class="panel">{{ channel.label }}: {{ kind ? kind.label : "none" }}</div>',
                },
                AddChannelForm: { template: '<div class="add" />' },
            },
        },
    });
}

describe('the notification channels page', () => {
    it('links the full notification label to the notifications tab and keeps the arrow decorative', () => {
        const link = mountPage([]).get('a[href="/settings.tracking.edit/notifications"]');
        expect(link.text()).toBe('Choose what notifies you');
        expect(link.get('svg').attributes('aria-hidden')).toBe('true');
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const telegram = channelKind({
            driver: 'apprise',
            code: 'tgram',
            label: 'Telegram',
            fields: [credentialField({ key: 'bot_token', label: 'Bot Token', type: 'password', secret: true })],
            popular: false,
        });
        const page = mount(Channels, {
            props: {
                page: {
                    channels: [
                        channel,
                        channelData({
                            id: 2,
                            driver: 'apprise',
                            kind: 'tgram',
                            kindLabel: 'Telegram',
                            label: 'Family',
                            mode: 'instant',
                            lastFailure: 'Timed out',
                        }),
                    ],
                    kinds: [...kinds, telegram],
                    labelMax: 60,
                    digestHour: 8,
                    defaultMode: 'digest',
                    push: {
                        publicKey: 'KEY',
                        devices: [
                            {
                                id: 3,
                                userAgent: 'Mozilla/5.0 Firefox/140.0',
                                fingerprint: 'here',
                                subscribedAt: '2026-10-01T12:00:00+00:00',
                                stale: false,
                            },
                        ],
                    },
                },
            },
            global: { stubs: settingsPageStubs },
        });

        await flushPromises();
        await expectAccessible(page);
    });

    it('says the bell is all there is until a channel is added', () => {
        const page = mountPage([]);

        expect(page.text()).toContain('No channels yet: notifications show only in the bell.');
        expect(page.find('.add').exists()).toBe(true);
    });

    it('lists every channel with its kind, none for a kind out of reach', () => {
        const page = mountPage([channel, { ...channel, id: 2, driver: 'apprise', kind: 'tgram', kindLabel: null, label: 'Old' }]);

        expect(page.findAll('.panel').map((panel) => panel.text())).toEqual(['Friends: Discord', 'Old: none']);
        expect(page.text()).not.toContain('No channels yet');
    });
});
