import { useChartCursor } from '@/composables/useChartCursor';
import type { ArrowSteps } from '@/lib/arrowKeys';
import { hideTooltip, tooltip } from '@/lib/tooltip';
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, useTemplateRef } from 'vue';

/** A chart of marks named by their hints; a `null` mark has no hint, like a day outside the range. */
function chart(hints: (string | null)[], steps?: ArrowSteps, startAt?: number) {
    const Chart = defineComponent({
        setup() {
            const root = useTemplateRef<HTMLElement>('root');

            return { cursor: useChartCursor(root, steps), hints, startAt };
        },
        template: `<div ref="root" tabindex="0" @focus="cursor.onFocus" @blur="cursor.onBlur" @keydown="cursor.onKeydown">
            <span v-for="(hint, index) in hints" :key="index" v-tooltip="hint" data-chart-mark :data-chart-start="index === startAt ? '' : undefined" />
            <button type="button">Zoom in</button>
        </div>`,
    });

    return mount(Chart, { attachTo: document.body });
}

/** Keyboard focus: the chart's stop reached by Tab, not by a click. */
function tabInto(wrapper: ReturnType<typeof chart>): void {
    vi.spyOn(HTMLElement.prototype, 'matches').mockImplementation(function (this: HTMLElement, selector: string) {
        return selector === ':focus-visible' ? this === document.activeElement : Element.prototype.matches.call(this, selector);
    });
    (wrapper.element as HTMLElement).focus();
}

async function press(wrapper: ReturnType<typeof chart>, key: string): Promise<void> {
    await wrapper.trigger('keydown', { key });
}

const shown = (): unknown => tooltip.value?.content ?? null;
const underCursor = (wrapper: ReturnType<typeof chart>): number =>
    wrapper.findAll('[data-chart-mark]').findIndex((mark) => mark.attributes('data-chart-cursor') !== undefined);

afterEach(() => {
    hideTooltip();
    vi.restoreAllMocks();
    document.body.innerHTML = '';
});

describe('useChartCursor', () => {
    it('opens on the first mark when the keyboard arrives, and says it', () => {
        const wrapper = chart(['Jan: 3', 'Feb: 5', 'Mar: 1']);

        tabInto(wrapper);

        expect(underCursor(wrapper)).toBe(0);
        expect(shown()).toBe('Jan: 3');
    });

    it('opens on the mark the chart asks to start from', () => {
        const wrapper = chart(['Mon', 'Tue', 'Wed'], undefined, 2);

        tabInto(wrapper);

        expect(shown()).toBe('Wed');
    });

    it('says nothing when the focus came from a click', () => {
        const wrapper = chart(['Jan: 3']);
        vi.spyOn(HTMLElement.prototype, 'matches').mockImplementation(function (this: HTMLElement, selector: string) {
            return selector === ':focus-visible' ? false : Element.prototype.matches.call(this, selector);
        });

        (wrapper.element as HTMLElement).focus();

        expect(shown()).toBeNull();
        expect(underCursor(wrapper)).toBe(-1);
    });

    it('walks the marks with the arrows, goes to the ends with Home and End, and stops at an edge', async () => {
        const wrapper = chart(['Jan: 3', 'Feb: 5', 'Mar: 1']);
        tabInto(wrapper);

        await press(wrapper, 'ArrowRight');
        expect(shown()).toBe('Feb: 5');
        await press(wrapper, 'End');
        expect(shown()).toBe('Mar: 1');
        await press(wrapper, 'ArrowRight');
        expect(shown()).toBe('Mar: 1');
        await press(wrapper, 'Home');
        expect(shown()).toBe('Jan: 3');
        await press(wrapper, 'ArrowLeft');
        expect(underCursor(wrapper)).toBe(0);
    });

    it('steps over a mark with nothing to say', async () => {
        const wrapper = chart(['Mon', null, 'Wed']);
        tabInto(wrapper);

        await press(wrapper, 'ArrowRight');

        expect(shown()).toBe('Wed');
    });

    it('moves a column across and a row down in a grid', async () => {
        // Two columns of three, in page order down each column, as a calendar's weeks are.
        const wrapper = chart(['w1 Mon', 'w1 Tue', 'w1 Wed', 'w2 Mon', 'w2 Tue', 'w2 Wed'], { right: 3, down: 1 });
        tabInto(wrapper);

        await press(wrapper, 'ArrowDown');
        expect(shown()).toBe('w1 Tue');
        await press(wrapper, 'ArrowRight');
        expect(shown()).toBe('w2 Tue');
        await press(wrapper, 'ArrowUp');
        expect(shown()).toBe('w2 Mon');
    });

    it('steps over a mark with nothing to say by the whole step, keeping to its row in a grid', async () => {
        // Three columns of two; the middle column's first day is outside the range.
        const wrapper = chart(['w1 Mon', 'w1 Tue', null, 'w2 Tue', 'w3 Mon', 'w3 Tue'], { right: 2, down: 1 });
        tabInto(wrapper);

        await press(wrapper, 'ArrowRight');

        expect(shown()).toBe('w3 Mon');
    });

    it('keeps the page from scrolling under the arrows, but leaves the keys of a control inside the chart alone', async () => {
        const wrapper = chart(['Jan: 3', 'Feb: 5']);
        tabInto(wrapper);
        const onChart = new KeyboardEvent('keydown', { key: 'ArrowRight', cancelable: true, bubbles: true });
        const onButton = new KeyboardEvent('keydown', { key: 'ArrowRight', cancelable: true, bubbles: true });

        wrapper.element.dispatchEvent(onChart);
        wrapper.find('button').element.dispatchEvent(onButton);

        expect(onChart.defaultPrevented).toBe(true);
        expect(onButton.defaultPrevented).toBe(false);
        expect(shown()).toBe('Feb: 5');
    });

    it('lets the cursor and the bubble go when the focus leaves', async () => {
        const wrapper = chart(['Jan: 3']);
        tabInto(wrapper);

        await wrapper.trigger('blur');

        expect(shown()).toBeNull();
        expect(underCursor(wrapper)).toBe(-1);
    });
});
