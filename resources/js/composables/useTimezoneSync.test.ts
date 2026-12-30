import { useTimezoneSync } from '@/composables/useTimezoneSync';
import { nth } from '@/test/lists';
import { setPageProps } from '@/test/page';
import { withSetup } from '@/test/withSetup';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const fetchMock = vi.fn();
const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;

beforeEach(() => {
    sessionStorage.clear();
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
    vi.unstubAllGlobals();
    fetchMock.mockReset();
    vi.restoreAllMocks();
});

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('useTimezoneSync', () => {
    it("reports the browser's zone once per session, in the background", async () => {
        fetchMock.mockResolvedValue(new Response(null, { status: 204 }));

        withSetup(() => useTimezoneSync());
        withSetup(() => useTimezoneSync());
        await flush();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const [url, init] = nth(fetchMock.mock.calls, 0);
        expect(url).toBe('/settings.timezone.detected');
        expect(init.method).toBe('PATCH');
        expect(JSON.parse(init.body)).toEqual({ detected_timezone: zone });
    });

    it('keeps the successful account claim when an earlier account fails later', async () => {
        const first = Promise.withResolvers<Response>();
        fetchMock.mockReturnValueOnce(first.promise).mockResolvedValue(new Response(null, { status: 204 }));
        const visit = (id: number) => {
            setPageProps({ auth: { user: { id, preferences: { detected_timezone: null } } } });
            withSetup(() => useTimezoneSync());
        };

        visit(1);
        visit(2);
        await flush();
        first.resolve(new Response(null, { status: 419 }));
        await flush();
        visit(2);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        visit(1);
        expect(fetchMock).toHaveBeenCalledTimes(3);
        await flush();
    });

    it('reports a new zone in the same tab even after a rejection', async () => {
        fetchMock.mockResolvedValue(new Response(null, { status: 422 }));
        const options = Intl.DateTimeFormat().resolvedOptions();
        const resolved = vi.spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions');
        for (const timeZone of ['Europe/Warsaw', 'America/Los_Angeles', 'America/Los_Angeles']) {
            resolved.mockReturnValue({ ...options, timeZone });
            withSetup(() => useTimezoneSync());
            await flush();
        }

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(JSON.parse(nth(fetchMock.mock.calls, 1)[1].body)).toEqual({ detected_timezone: 'America/Los_Angeles' });
    });

    it('stays quiet when the server already knows the zone, or nobody is signed in', async () => {
        setPageProps({ auth: { user: { id: 1, preferences: { detected_timezone: zone } } } });
        withSetup(() => useTimezoneSync());

        setPageProps({ auth: { user: null } });
        withSetup(() => useTimezoneSync());
        await flush();

        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('tries again on a later page when the report failed, but not after a 422', async () => {
        fetchMock.mockResolvedValueOnce(new Response(null, { status: 419 }));
        withSetup(() => useTimezoneSync());
        await flush();
        expect(sessionStorage.length).toBe(0);

        fetchMock.mockResolvedValueOnce(new Response(null, { status: 422 }));
        withSetup(() => useTimezoneSync());
        await flush();
        expect(sessionStorage.length).toBe(1);
    });

    it('releases the claim when the connection drops', async () => {
        fetchMock.mockRejectedValueOnce(new TypeError('offline'));
        withSetup(() => useTimezoneSync());
        await flush();

        expect(sessionStorage.length).toBe(0);
    });
});
