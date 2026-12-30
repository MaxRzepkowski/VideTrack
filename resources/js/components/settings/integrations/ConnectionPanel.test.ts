import ConnectionPanel from '@/components/settings/integrations/ConnectionPanel.vue';
import { jsonFetch } from '@/lib/http';
import { connectDef, connectionCard, credentialField } from '@/test/factories';
import { testPage } from '@/test/page';
import type { ConnectDef, ConnectionCard } from '@/types/integrations';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/http', () => ({ jsonFetch: vi.fn() }));
vi.mock('@/composables/useConfirm', () => import('@/test/confirm'));

const fetchMock = vi.mocked(jsonFetch);

const simkl = connectDef({ service: 'simkl', name: 'Simkl', method: 'device', autoImportMinutes: 360, errorKey: 'connection_simkl' });

const json = (body: unknown, status = 200): Response =>
    new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

const started = (userCode: string, expiresIn = 900) =>
    json({ userCode, verificationUri: 'https://simkl.com/pin', verificationUriComplete: null, expiresIn, interval: 5 });

const tracearr = connectDef({
    fields: [
        credentialField({ key: 'url', label: 'Address' }),
        credentialField({ key: 'key', label: 'API key', type: 'password', help: 'Settings – API' }),
    ],
});

const card = connectionCard();

// The page holds the connection; the panel hands a new one back through v-model.
const mountPanel = (connect: ConnectDef = simkl, connection: ConnectionCard | null = null) => {
    const panel = mount(ConnectionPanel, {
        props: { connect, connection, 'onUpdate:connection': (next: ConnectionCard | null) => panel.setProps({ connection: next }) },
    });

    return panel;
};

describe('ConnectionPanel', () => {
    beforeEach(() => vi.useFakeTimers());

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        fetchMock.mockReset();
    });

    it('says why the service would not start, under the card', async () => {
        fetchMock.mockResolvedValueOnce(
            json({ message: 'Simkl is unreachable: timed out', errors: { connection: ['Simkl is unreachable: timed out'] } }, 422),
        );
        const panel = mountPanel();

        await panel.find('form').trigger('submit');
        await flushPromises();

        expect(panel.text()).toContain('Simkl is unreachable: timed out');
    });

    it('shows the code to approve and asks again on the service’s interval', async () => {
        fetchMock.mockResolvedValueOnce(started('ABCD-EFGH')).mockResolvedValueOnce(json({ status: 'pending' }));
        const panel = mountPanel();

        await panel.find('form').trigger('submit');
        await flushPromises();
        expect(panel.text()).toContain('ABCD-EFGH');

        await vi.advanceTimersByTimeAsync(5000);

        expect(fetchMock).toHaveBeenLastCalledWith('/settings.connections.device.poll/simkl', { method: 'POST', body: undefined });
        expect(panel.text()).toContain('ABCD-EFGH');
    });

    it('does not start any timers when the panel closes before the code arrives', async () => {
        const request = Promise.withResolvers<Response>();
        fetchMock.mockReturnValueOnce(request.promise);
        const panel = mountPanel();

        await panel.get('form').trigger('submit');
        panel.unmount();
        request.resolve(started('LATE'));
        await flushPromises();
        await vi.advanceTimersByTimeAsync(6000);

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(vi.getTimerCount()).toBe(0);
    });

    it('keeps waiting for a newer attempt when the first request fails late', async () => {
        const first = Promise.withResolvers<Response>();
        const next = Promise.withResolvers<Response>();
        fetchMock.mockReturnValueOnce(first.promise).mockReturnValueOnce(next.promise);
        const panel = mountPanel();
        await panel.get('form').trigger('submit');
        await panel.get('form').trigger('submit');
        first.resolve(json({ message: 'Old refusal' }, 422));
        await flushPromises();
        expect(panel.text()).not.toContain('Old refusal');
        expect(panel.get('button').attributes('aria-busy')).toBe('true');

        next.resolve(started('ACTIVE'));
        await flushPromises();
        expect(panel.text()).toContain('ACTIVE');
        panel.unmount();
    });

    it('stops at the local deadline even when every poll fails', async () => {
        fetchMock.mockResolvedValueOnce(started('TEMP', 10)).mockImplementation(async () => json({}, 503));
        const panel = mountPanel();
        await panel.get('form').trigger('submit');
        await flushPromises();
        await vi.advanceTimersByTimeAsync(30000);

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(vi.getTimerCount()).toBe(0);
        expect(panel.text()).toContain('The code expired. Start again.');
        expect(panel.find('form').exists()).toBe(true);
    });

    it('checks the deadline when the tab wakes and ignores a late approval', async () => {
        const pending = Promise.withResolvers<Response>();
        fetchMock.mockResolvedValueOnce(started('TEMP', 10)).mockReturnValueOnce(pending.promise);
        const panel = mountPanel();
        await panel.get('form').trigger('submit');
        await flushPromises();
        await vi.advanceTimersByTimeAsync(5000);
        vi.setSystemTime(Date.now() + 6000);
        pending.resolve(json({ status: 'connected', connection: card }));
        await flushPromises();

        expect(panel.emitted('update:connection')).toBeUndefined();
        expect(panel.text()).toContain('The code expired. Start again.');
        expect(vi.getTimerCount()).toBe(0);
    });

    it('accepts a connection before expiry and stops both timers', async () => {
        fetchMock.mockResolvedValueOnce(started('VALID', 10)).mockResolvedValueOnce(json({ status: 'connected', connection: card }));
        const panel = mountPanel();
        await panel.get('form').trigger('submit');
        await flushPromises();
        await vi.advanceTimersByTimeAsync(15000);

        expect(panel.emitted('update:connection')).toEqual([[card]]);
        expect(panel.text()).toContain('Connected as alex');
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(vi.getTimerCount()).toBe(0);
    });

    it('ends the attempt when the code expired, or the service refused it, and says so', async () => {
        fetchMock
            .mockResolvedValueOnce(started('ABCD-EFGH'))
            .mockResolvedValueOnce(json({ status: 'expired' }))
            .mockResolvedValueOnce(started('IJKL-MNOP'))
            .mockResolvedValueOnce(json({ status: 'failed', message: 'Simkl did not accept this Client ID.' }));
        const panel = mountPanel();

        await panel.find('form').trigger('submit');
        await flushPromises();
        await vi.advanceTimersByTimeAsync(5000);

        expect(panel.text()).toContain('The code expired. Start again.');
        expect(panel.text()).not.toContain('ABCD-EFGH');

        await panel.find('form').trigger('submit');
        await flushPromises();
        await vi.advanceTimersByTimeAsync(5000);

        expect(panel.text()).toContain('Simkl did not accept this Client ID.');
        expect(panel.text()).not.toContain('IJKL-MNOP');
    });

    it('lets a late answer about a cancelled code go, so it cannot end the attempt begun since', async () => {
        let answerOldPoll: (response: Response) => void = () => undefined;
        fetchMock
            .mockResolvedValueOnce(started('OLD-CODE'))
            .mockImplementationOnce(() => new Promise<Response>((resolve) => (answerOldPoll = resolve)))
            .mockResolvedValueOnce(json({ status: 'cancelled' }))
            .mockResolvedValueOnce(started('NEW-CODE'));
        const panel = mountPanel();

        await panel.find('form').trigger('submit');
        await flushPromises();
        await vi.advanceTimersByTimeAsync(5000);

        await panel.find('button').trigger('click'); // Cancel
        await flushPromises();
        await panel.find('form').trigger('submit'); // Connect again
        await flushPromises();

        answerOldPoll(json({ status: 'connected', connection: card }));
        await flushPromises();

        expect(panel.text()).toContain('NEW-CODE');
        expect(panel.emitted('update:connection')).toBeUndefined();
        expect(panel.text()).not.toContain('The code expired. Start again.');
    });

    it('asks for what a device code needs first, sends it, and names a field the service would not take', async () => {
        fetchMock
            .mockResolvedValueOnce(json({ message: 'Required.', errors: { 'values.client_id': ['Enter the Client ID.'] } }, 422))
            .mockResolvedValueOnce(started('ABCD-EFGH'));
        const panel = mountPanel({
            ...simkl,
            fields: [credentialField({ key: 'client_id', label: 'Client ID of your Simkl app', type: 'text' })],
        });

        await panel.find('form').trigger('submit');
        await flushPromises();
        expect(panel.text()).toContain('Enter the Client ID.');

        await panel.find('input').setValue('client-of-alex');
        await panel.find('form').trigger('submit');
        await flushPromises();

        expect(fetchMock).toHaveBeenLastCalledWith('/settings.connections.device.begin/simkl', {
            method: 'POST',
            body: { values: { client_id: 'client-of-alex' } },
        });
        expect(panel.text()).toContain('ABCD-EFGH');
    });

    it('checks a pasted key, names a field the service would not take, and says under the form why connecting failed', async () => {
        fetchMock
            .mockResolvedValueOnce(json({ message: 'The key is wrong.', errors: { 'values.key': ['The key is wrong.'] } }, 422))
            .mockResolvedValueOnce(
                json({
                    choices: [
                        { id: 'u1', label: 'alex' },
                        { id: 'u2', label: 'guest' },
                    ],
                }),
            )
            .mockResolvedValueOnce(json({ message: 'Tracearr is unreachable.', errors: { connection: ['Tracearr is unreachable.'] } }, 422));
        const panel = mountPanel(tracearr);

        await panel.find('input[type="url"]').setValue('https://tracearr.example.test');
        await panel.find('input[type="password"]').setValue('trr_pub_wrong');
        await panel.find('form').trigger('submit');
        await flushPromises();
        expect(panel.text()).toContain('The key is wrong.');

        await panel.find('form').trigger('submit');
        await flushPromises();
        expect(panel.text()).toContain('Which user are you?');

        await panel.find('select').setValue('u1');
        await panel.find('form').trigger('submit');
        await flushPromises();

        expect(fetchMock).toHaveBeenLastCalledWith('/settings.connections.connect/tracearr', {
            method: 'POST',
            body: { values: { url: 'https://tracearr.example.test', key: 'trr_pub_wrong' }, choice: 'u1' },
        });
        expect(panel.text()).toContain('Tracearr is unreachable.');
        expect(panel.emitted('update:connection')).toBeUndefined();
    });

    it('connects at once when the key checks out and the service holds nothing to pick', async () => {
        fetchMock.mockResolvedValueOnce(json({ choices: [] })).mockResolvedValueOnce(json({ status: 'connected', connection: card }));
        const panel = mountPanel(tracearr);

        await panel.find('input[type="url"]').setValue('https://tracearr.example.test');
        await panel.find('input[type="password"]').setValue('trr_pub_alex');
        await panel.find('form').trigger('submit');
        await flushPromises();

        expect(fetchMock).toHaveBeenLastCalledWith('/settings.connections.connect/tracearr', {
            method: 'POST',
            body: { values: { url: 'https://tracearr.example.test', key: 'trr_pub_alex' }, choice: null },
        });
        expect(panel.emitted('update:connection')?.[0]).toEqual([card]);
        expect(panel.text()).toContain('Connected as alex');
    });

    it('asks to connect again once the connection stopped working, and holds the account as soon as it does', async () => {
        const expired = connectionCard({ status: 'expired' });
        fetchMock.mockResolvedValueOnce(json({ choices: [] })).mockResolvedValueOnce(json({ status: 'connected', connection: card }));
        const panel = mountPanel(tracearr, expired);

        expect(panel.text()).toContain('This connection stopped working.');
        expect(panel.text()).not.toContain('Connected as alex');

        await panel.find('form').trigger('submit');
        await flushPromises();

        expect(panel.text()).not.toContain('This connection stopped working.');
        expect(panel.text()).toContain('Connected as alex');
    });

    it('keeps the form ready to send again when connecting after a check with nothing to pick is refused', async () => {
        fetchMock
            .mockResolvedValueOnce(json({ choices: [] }))
            .mockResolvedValueOnce(json({ message: 'Tracearr is unreachable.', errors: { connection: ['Tracearr is unreachable.'] } }, 422));
        const panel = mountPanel(tracearr);

        await panel.find('input[type="url"]').setValue('https://tracearr.example.test');
        await panel.find('input[type="password"]').setValue('trr_pub_alex');
        await panel.find('form').trigger('submit');
        await flushPromises();

        expect(panel.text()).toContain('Tracearr is unreachable.');
        expect(panel.find('select').exists()).toBe(false);
        expect(panel.find('button[type="submit"]').attributes('disabled')).toBeUndefined();
    });

    it.each([
        ['starting a device code', simkl, [], 'Something went wrong.'],
        ['checking a key', tracearr, [], 'Something went wrong.'],
        ['connecting after a check with nothing to pick', tracearr, [json({ choices: [] })], 'Something went wrong.'],
    ])('says so under the card when the server never answers %s', async (_step, connect, answered, told) => {
        for (const answer of answered) {
            fetchMock.mockResolvedValueOnce(answer);
        }

        fetchMock.mockRejectedValueOnce(new TypeError('Failed to fetch'));
        const panel = mountPanel(connect);

        for (const field of panel.findAll('input')) {
            await field.setValue('https://tracearr.example.test');
        }

        await panel.find('form').trigger('submit');
        await flushPromises();

        expect(panel.text()).toContain(told);
        expect(panel.find('button[type="submit"]').attributes('disabled')).toBeUndefined();
    });

    it('lets go of a connection once the user confirms', async () => {
        const destroy = vi.spyOn(router, 'delete').mockImplementation(() => undefined);
        const panel = mountPanel(tracearr, card);

        expect(panel.text()).toContain('alex');

        await panel.find('button').trigger('click');
        await flushPromises();

        expect(destroy).toHaveBeenCalledWith('/settings.connections.destroy/7', { preserveScroll: true });
    });

    it('sends the browser to the service for a trip there and back, and keeps nothing of it in the page', async () => {
        const trip: ConnectDef = {
            service: 'fake-redirect',
            name: 'Fake Redirect',
            method: 'redirect',
            fields: [],
            autoImportMinutes: 1440,
            connection: null,
            errorKey: 'connection_fake-redirect',
        };
        const assign = vi.fn();
        vi.stubGlobal('location', { ...window.location, assign });
        fetchMock.mockResolvedValueOnce(json({ url: 'https://example.test/authorize?state=state-of-alex' }));
        const panel = mountPanel(trip);

        await panel.find('button').trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith('/settings.connections.redirect.begin/fake-redirect', { method: 'POST', body: undefined });
        expect(assign).toHaveBeenCalledWith('https://example.test/authorize?state=state-of-alex');
    });

    it('says why a trip to the service came back refused, and why one could not start', async () => {
        const trip: ConnectDef = {
            service: 'fake-redirect',
            name: 'Fake Redirect',
            method: 'redirect',
            fields: [],
            autoImportMinutes: 1440,
            connection: null,
            errorKey: 'connection_fake-redirect',
        };
        testPage.props.errors = { 'connection_fake-redirect': 'You turned the connection down.', connection_other: 'Not this card.' };
        const panel = mountPanel(trip);

        expect(panel.text()).toContain('You turned the connection down.');
        expect(panel.text()).not.toContain('Not this card.');

        fetchMock.mockResolvedValueOnce(json({ errors: { connection: ['Fake Redirect is unreachable.'] } }, 422));
        await panel.find('button').trigger('click');
        await flushPromises();

        expect(panel.text()).toContain('Fake Redirect is unreachable.');
    });
});
