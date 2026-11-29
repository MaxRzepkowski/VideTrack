import Integrations from '@/pages/settings/Integrations.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed } from '@/test/dom';
import { credentialField, scrobbleSource, webhookEndpoint } from '@/test/factories';
import { settingsPageStubs } from '@/test/stubs';
import type { ConnectionCard, ConnectionSourceData, IntegrationsPage, ScrobbleSourceData } from '@/types/integrations';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { defineComponent, h } from 'vue';

const held: ConnectionCard = { id: 3, service: 'simkl', account: 'alex', status: 'active', autoImport: true, lastImportedAt: null, lastError: null };

const webhook = (code: string, name: string): ScrobbleSourceData => ({
    code,
    name,
    description: '',
    notice: null,
    instructions: [],
    canTest: false,
    endpointLimit: 3,
    endpoints: [],
});

const account = (code: string, label: string, connection: ConnectionCard | null = null): ConnectionSourceData => ({
    code,
    label,
    description: '',
    notes: [],
    connect: { service: code, name: label, method: 'form', fields: [], autoImportMinutes: 60, connection, errorKey: `connection_${code}` },
});

const page = (overrides: Partial<IntegrationsPage> = {}): IntegrationsPage => ({
    webhooks: [webhook('jellyfin', 'Jellyfin'), webhook('plex', 'Plex')],
    accounts: [account('simkl', 'Simkl', held), account('tracearr', 'Tracearr')],
    connected: [
        { kind: 'webhook', code: 'jellyfin' },
        { kind: 'account', code: 'simkl' },
    ],
    available: [
        { kind: 'webhook', code: 'plex' },
        { kind: 'account', code: 'tracearr' },
    ],
    selected: null,
    ...overrides,
});

// The cards stand in by name, and an account card can be told it connected.
const Card = (name: string) =>
    defineComponent({
        props: { source: { type: Object, required: true } },
        emits: ['update:connection'],
        setup:
            (props, { emit }) =>
            () =>
                h('button', { 'data-card': `${name}:${(props.source as { code: string }).code}`, onClick: () => emit('update:connection', held) }),
    });

const mountPage = (data: IntegrationsPage = page()) =>
    mount(Integrations, {
        props: { page: data },
        attachTo: document.body,
        global: {
            stubs: {
                ...settingsPageStubs,
                WebhookSourceCard: Card('webhook'),
                AccountSourceCard: Card('account'),
            },
        },
    });

const sections = (wrapper: ReturnType<typeof mountPage>) =>
    wrapper.findAll('section').map((section) => ({
        title: section.find('h3').text(),
        cards: section.findAll('[data-card]').map((card) => card.attributes('data-card')),
        tiles: section.findAll('li').map((tile) => tile.text()),
    }));

describe('Integrations', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const jellyfin = scrobbleSource({
            description: 'What you finish on your Jellyfin server.',
            instructions: [
                { title: 'Install the plugin', body: 'Add the Webhook plugin to the server.', code: 'https://tracker.example.com/webhooks/1' },
            ],
            canTest: true,
            endpoints: [
                webhookEndpoint({
                    id: 1,
                    label: 'Living room',
                    serverUsername: 'alex',
                    lastReceivedAt: '2026-10-09T20:00:00+00:00',
                    deliveries: [
                        {
                            id: 1,
                            status: 'accepted',
                            kind: 'complete',
                            label: 'The Matrix (1999)',
                            message: null,
                            at: '2026-10-09T20:00:00+00:00',
                            payload: null,
                        },
                    ],
                }),
            ],
        });
        const simkl = account('simkl', 'Simkl', { ...held, lastImportedAt: '2026-10-10T08:00:00+00:00' });
        const tracearr: ConnectionSourceData = {
            ...account('tracearr', 'Tracearr'),
            notes: [{ text: 'Needs an API key.', url: 'https://example.com/keys', linkText: 'Make a key' }],
            connect: {
                ...account('tracearr', 'Tracearr').connect,
                fields: [
                    credentialField({ key: 'url', label: 'Address' }),
                    credentialField({ key: 'key', label: 'API key', type: 'password', secret: true }),
                ],
            },
        };
        const wrapper = mount(Integrations, {
            props: { page: page({ webhooks: [jellyfin, webhook('plex', 'Plex')], accounts: [simkl, tracearr], selected: 'tracearr' }) },
            global: { stubs: settingsPageStubs },
        });

        await buttonNamed(wrapper, 'How to set it up').trigger('click');

        await expectAccessible(wrapper);
    });

    it('shows what is set up on top and the rest as tiles to add, with no card open', () => {
        expect(sections(mountPage())).toEqual([
            { title: 'Connected', cards: ['webhook:jellyfin', 'account:simkl'], tiles: [] },
            { title: 'Add', cards: [], tiles: ['Plex', 'Tracearr'] },
        ]);
    });

    it('opens a tile’s card under the grid, and closes it on a second click', async () => {
        const wrapper = mountPage();
        const tile = () => wrapper.findAll('li button')[1]!;

        await tile().trigger('click');

        expect(sections(wrapper)[1]?.cards).toEqual(['account:tracearr']);
        expect(tile().attributes('aria-pressed')).toBe('true');

        await tile().trigger('click');

        expect(sections(wrapper)[1]?.cards).toEqual([]);
    });

    it('moves an account connected on its card to the top without a reload', async () => {
        const wrapper = mountPage();

        await wrapper.findAll('li button')[1]!.trigger('click');
        await wrapper.find('[data-card="account:tracearr"]').trigger('click');

        expect(sections(wrapper)).toEqual([
            { title: 'Connected', cards: ['webhook:jellyfin', 'account:simkl', 'account:tracearr'], tiles: [] },
            { title: 'Add', cards: [], tiles: ['Plex'] },
        ]);
    });

    it('opens the card a trip to the service came back to without connecting', () => {
        expect(sections(mountPage(page({ selected: 'tracearr' })))[1]?.cards).toEqual(['account:tracearr']);
    });

    it('leaves out a section with nothing in it', () => {
        const wrapper = mountPage(page({ connected: [], accounts: [account('tracearr', 'Tracearr')] }));

        expect(sections(wrapper).map((section) => section.title)).toEqual(['Add']);
    });
});
