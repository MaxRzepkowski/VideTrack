import { POLL_MS, usePolledWhile } from '@/composables/usePolledWhile';
import { jsonFetch } from '@/lib/http';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref, type Ref } from 'vue';

vi.mock('@/lib/http', async (actual) => ({ ...(await actual<typeof import('@/lib/http')>()), jsonFetch: vi.fn() }));

type List = { busy: boolean; label: string };

function host(props: Ref<List>) {
    let polled: Ref<List> | undefined;
    const wrapper = mount(
        defineComponent({
            setup() {
                polled = usePolledWhile(
                    () => props.value,
                    () => '/list',
                    (list) => list.busy,
                );

                return () => h('p', polled?.value.label);
            },
        }),
    );

    return wrapper;
}

describe('usePolledWhile', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => {
        vi.useRealTimers();
        vi.mocked(jsonFetch).mockReset();
    });

    it('asks again while the list is under way and shows the answer', async () => {
        vi.mocked(jsonFetch).mockResolvedValue(new Response(JSON.stringify({ busy: false, label: 'done' })));
        const wrapper = host(ref({ busy: true, label: 'working' }));

        vi.advanceTimersByTime(3000);
        await flushPromises();

        expect(jsonFetch).toHaveBeenCalledWith('/list');
        expect(wrapper.text()).toBe('done');
    });

    it('leaves a settled list alone', () => {
        host(ref({ busy: false, label: 'done' }));

        vi.advanceTimersByTime(9000);

        expect(jsonFetch).not.toHaveBeenCalled();
    });

    it('drops an answer to a question asked before the page changed the list', async () => {
        let answer: (response: Response) => void = () => {};
        vi.mocked(jsonFetch).mockReturnValue(new Promise((resolve) => (answer = resolve)));
        const props = ref({ busy: true, label: 'working' });
        const wrapper = host(props);

        vi.advanceTimersByTime(3000);
        props.value = { busy: false, label: 'cleared' };
        await flushPromises();
        answer(new Response(JSON.stringify({ busy: true, label: 'stale' })));
        await flushPromises();

        expect(wrapper.text()).toBe('cleared');
    });
});

describe('usePolledWhile in a hidden tab and past the session', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => {
        vi.mocked(jsonFetch).mockReset();
        Object.defineProperty(document, 'hidden', { configurable: true, value: false });
    });

    const hide = (hidden: boolean) => {
        Object.defineProperty(document, 'hidden', { configurable: true, value: hidden });
        document.dispatchEvent(new Event('visibilitychange'));
    };

    it('asks nothing while the tab is hidden, and asks at once when it comes back', async () => {
        vi.mocked(jsonFetch).mockResolvedValue(new Response(JSON.stringify({ busy: true, label: 'working' })));
        const wrapper = host(ref({ busy: true, label: 'working' }));

        hide(true);
        vi.advanceTimersByTime(POLL_MS * 3);
        expect(jsonFetch).not.toHaveBeenCalled();

        hide(false);
        await flushPromises();
        expect(jsonFetch).toHaveBeenCalledTimes(1);
        wrapper.unmount();
    });

    it.each([401, 419])('stops asking once the session has ended (%i)', async (status) => {
        vi.mocked(jsonFetch).mockResolvedValue(new Response('', { status }));
        const wrapper = host(ref({ busy: true, label: 'working' }));

        vi.advanceTimersByTime(POLL_MS);
        await flushPromises();
        vi.advanceTimersByTime(POLL_MS * 3);
        await flushPromises();

        expect(jsonFetch).toHaveBeenCalledTimes(1);
        wrapper.unmount();
    });

    it('keeps asking after the connection drops for a moment', async () => {
        vi.mocked(jsonFetch)
            .mockRejectedValueOnce(new TypeError('Failed to fetch'))
            .mockResolvedValue(new Response(JSON.stringify({ busy: true, label: 'working' })));
        const wrapper = host(ref({ busy: true, label: 'working' }));

        vi.advanceTimersByTime(POLL_MS);
        await flushPromises();
        vi.advanceTimersByTime(POLL_MS);
        await flushPromises();

        expect(jsonFetch).toHaveBeenCalledTimes(2);
        wrapper.unmount();
    });

    it('lets an error other than a dropped connection out, and asks again after it', async () => {
        const broken = new RangeError('a bug');
        const unhandled: unknown[] = [];
        const onRejection = (reason: unknown) => unhandled.push(reason);
        process.on('unhandledRejection', onRejection);
        vi.mocked(jsonFetch)
            .mockRejectedValueOnce(broken)
            .mockResolvedValue(new Response(JSON.stringify({ busy: true, label: 'working' })));
        const wrapper = host(ref({ busy: true, label: 'working' }));

        await vi.advanceTimersByTimeAsync(POLL_MS);
        // The rejection is reported once the real event loop turns.
        vi.useRealTimers();
        await new Promise((resolve) => setTimeout(resolve, 0));
        process.off('unhandledRejection', onRejection);
        vi.useFakeTimers();

        expect(unhandled).toEqual([broken]);

        // Not stuck on the question that failed: the next one goes out.
        document.dispatchEvent(new Event('visibilitychange'));
        await flushPromises();
        expect(jsonFetch).toHaveBeenCalledTimes(2);
        wrapper.unmount();
    });
});
