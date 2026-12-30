import { renewPushSubscription } from '@/lib/push';
import { registerServiceWorker, removeServiceWorker, UPDATE_CHECK_INTERVAL_MS } from '@/lib/pwa';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { toast } from 'vue-sonner';

const workbox = vi.hoisted(() => ({
    listeners: new Map<string, ((event: { isUpdate: boolean }) => void)[]>(),
    register: vi.fn(),
    messageSkipWaiting: vi.fn(),
}));

vi.mock('workbox-window', () => ({
    Workbox: class {
        register = workbox.register;
        messageSkipWaiting = workbox.messageSkipWaiting;

        addEventListener(name: string, listener: (event: { isUpdate: boolean }) => void): void {
            workbox.listeners.set(name, [...(workbox.listeners.get(name) ?? []), listener]);
        }
    },
}));

vi.mock('vue-sonner', () => ({ toast: vi.fn() }));
vi.mock('@/lib/push', () => ({ renewPushSubscription: vi.fn() }));

function fire(name: string, isUpdate = false): void {
    const listeners = workbox.listeners.get(name);

    if (listeners === undefined) {
        throw new Error(`Nothing listens to ${name}.`);
    }

    listeners.forEach((listener) => listener({ isUpdate }));
}

function accept(): void {
    const action = vi.mocked(toast).mock.calls.at(-1)?.[1]?.action;
    expect(action).toMatchObject({ label: 'Reload' });
    (action as { onClick: () => void }).onClick();
}

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    workbox.listeners.clear();
});

describe('registerServiceWorker', () => {
    it('offers a waiting version and reloads the tab once the user takes it', () => {
        vi.stubGlobal('navigator', { serviceWorker: {} });
        workbox.register.mockResolvedValue(undefined);
        const reload = vi.fn();
        vi.stubGlobal('location', { reload });

        registerServiceWorker();
        expect(workbox.register).toHaveBeenCalled();
        expect(toast).not.toHaveBeenCalled();

        fire('waiting');
        expect(toast).toHaveBeenCalledWith('A new version is available.', expect.objectContaining({ id: 'app-update', duration: Infinity }));

        accept();
        expect(workbox.messageSkipWaiting).toHaveBeenCalled();
        expect(reload).not.toHaveBeenCalled();

        fire('controlling');
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('keeps the offer usable when another tab activates an update', () => {
        vi.stubGlobal('navigator', { serviceWorker: {} });
        workbox.register.mockResolvedValue(undefined);
        const reload = vi.fn();
        vi.stubGlobal('location', { reload });

        registerServiceWorker();
        fire('waiting');
        fire('waiting');

        // The same toast id: the second offer takes the place of the first.
        const ids = vi.mocked(toast).mock.calls.map(([, options]) => options?.id);
        expect(ids).toEqual(['app-update', 'app-update']);

        fire('controlling');
        expect(reload).not.toHaveBeenCalled();
        accept();
        expect(workbox.messageSkipWaiting).not.toHaveBeenCalled();
        expect(reload).toHaveBeenCalledTimes(1);
        accept();
        fire('controlling');
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('records consent before activation and only reloads once', () => {
        vi.stubGlobal('navigator', { serviceWorker: {} });
        workbox.register.mockResolvedValue(undefined);
        workbox.messageSkipWaiting.mockImplementationOnce(() => fire('controlling'));
        const reload = vi.fn();
        vi.stubGlobal('location', { reload });

        registerServiceWorker();
        fire('waiting');
        accept();
        expect(reload).toHaveBeenCalledTimes(1);
        fire('controlling');
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('offers a local reload even if activation overtakes the waiting notification', () => {
        vi.stubGlobal('navigator', { serviceWorker: {} });
        workbox.register.mockResolvedValue(undefined);
        const reload = vi.fn();
        vi.stubGlobal('location', { reload });
        registerServiceWorker();
        fire('controlling', true);
        expect(reload).not.toHaveBeenCalled();
        accept();
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('does not reload when the first install takes control', () => {
        vi.stubGlobal('navigator', { serviceWorker: {} });
        workbox.register.mockResolvedValue(undefined);
        const reload = vi.fn();
        vi.stubGlobal('location', { reload });

        registerServiceWorker();
        fire('controlling');

        expect(reload).not.toHaveBeenCalled();
        expect(toast).not.toHaveBeenCalled();
    });

    it('asks the server for a new version on every interval', async () => {
        vi.useFakeTimers();
        vi.stubGlobal('navigator', { serviceWorker: {} });
        const update = vi.fn().mockResolvedValue(undefined);
        workbox.register.mockResolvedValue({ update });

        registerServiceWorker();
        await vi.advanceTimersByTimeAsync(UPDATE_CHECK_INTERVAL_MS - 1);
        expect(renewPushSubscription).toHaveBeenCalledWith({ update });
        expect(update).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(1);
        expect(update).toHaveBeenCalledTimes(1);
    });

    it('stays out of a browser without service workers', () => {
        vi.stubGlobal('navigator', {});

        registerServiceWorker();

        expect(workbox.register).not.toHaveBeenCalled();
    });
});

describe('removeServiceWorker', () => {
    it('unregisters every worker the origin has', async () => {
        const unregister = vi.fn().mockResolvedValue(true);
        vi.stubGlobal('navigator', { serviceWorker: { getRegistrations: () => Promise.resolve([{ unregister }, { unregister }]) } });

        removeServiceWorker();
        await vi.waitFor(() => expect(unregister).toHaveBeenCalledTimes(2));
    });
});
