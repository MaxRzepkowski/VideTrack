import ClampedText from '@/components/ClampedText.vue';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// The resize the browser would report, fired by the test.
let resized: () => void = () => undefined;

beforeEach(() => {
    vi.stubGlobal(
        'ResizeObserver',
        class {
            constructor(callback: () => void) {
                resized = callback;
            }

            observe(): void {}

            disconnect(): void {}
        },
    );
});

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

function overflowing(scrollHeight: number): void {
    vi.spyOn(HTMLElement.prototype, 'scrollHeight', 'get').mockReturnValue(scrollHeight);
    vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(100);
}

describe('ClampedText', () => {
    it('offers no toggle for a text that fits the clamp', async () => {
        overflowing(100);
        const wrapper = mount(ClampedText, { props: { text: 'Short.' } });
        await flushPromises();

        expect(wrapper.find('button').exists()).toBe(false);
        expect(wrapper.find('p').classes()).toContain('line-clamp-6');
    });

    it('offers the toggle once a narrower window clamps the text, and drops it when it fits again', async () => {
        overflowing(100);
        const wrapper = mount(ClampedText, { props: { text: 'Grows long.' } });
        await flushPromises();

        overflowing(300);
        resized();
        await flushPromises();
        expect(wrapper.find('button').exists()).toBe(true);

        overflowing(100);
        resized();
        await flushPromises();
        expect(wrapper.find('button').exists()).toBe(false);
    });

    it('opens a text that overflows and closes it again', async () => {
        overflowing(300);
        const wrapper = mount(ClampedText, { props: { text: 'Long.' } });
        await flushPromises();

        await wrapper.find('button').trigger('click');
        expect(wrapper.find('p').classes()).not.toContain('line-clamp-6');
        expect(wrapper.find('button').text()).toBe('Show less');

        await wrapper.find('button').trigger('click');
        expect(wrapper.find('p').classes()).toContain('line-clamp-6');
    });

    it('keeps visible and wrapping links active, excluding only fully clipped links from keyboard navigation', async () => {
        overflowing(300);
        const wrapper = mount(ClampedText, {
            props: { text: 'Linked text' },
            slots: { default: '<a href="/first">First</a><a href="/last">Last</a>' },
        });
        const first = wrapper.get<HTMLAnchorElement>('a[href="/first"]').element;
        const last = wrapper.get<HTMLAnchorElement>('a[href="/last"]').element;
        const rects = (...tops: number[]): DOMRectList => {
            const boxes = tops.map((top) => new DOMRect(0, top, 80, 20));
            return Object.assign(boxes, { item: (index: number) => boxes[index] ?? null });
        };
        vi.spyOn(wrapper.get('p').element, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 200, 100));
        vi.spyOn(first, 'getClientRects').mockReturnValue(rects(80, 100));
        const layout = vi.spyOn(last, 'getClientRects').mockReturnValue(rects(120));
        resized();
        await flushPromises();

        expect(first.inert).toBe(false);
        expect(last.inert).toBe(true);
        await wrapper.get('button').trigger('click');
        expect(last.inert).toBe(false);
        await wrapper.get('button').trigger('click');
        expect(last.inert).toBe(true);
        layout.mockReturnValue(rects(60));
        resized();
        expect(last.inert).toBe(false);
    });

    it('clamps to as many lines as it is told', async () => {
        overflowing(300);
        const wrapper = mount(ClampedText, { props: { text: 'A long storyline.', lines: 4 } });
        await flushPromises();

        expect(wrapper.find('p').classes()).toContain('line-clamp-4');
        expect(wrapper.find('button').exists()).toBe(true);
    });
});
