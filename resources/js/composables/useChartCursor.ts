import { hasTooltip, openTooltipOf } from '@/directives/tooltip';
import { hideTooltip } from '@/lib/tooltip';
import type { Ref } from 'vue';

/** How the arrows move over a chart's marks, in steps through them in page order. */
export interface ChartSteps {
    right: number;
    down: number;
}

/** A row of marks: every arrow goes on to the next one or back. */
const IN_A_ROW: ChartSteps = { right: 1, down: 1 };

const KEY_STEPS: Record<string, (steps: ChartSteps) => number> = {
    ArrowRight: (steps) => steps.right,
    ArrowLeft: (steps) => -steps.right,
    ArrowDown: (steps) => steps.down,
    ArrowUp: (steps) => -steps.down,
};

/**
 * The keyboard's way into a chart whose marks are pictures (bars, squares,
 * countries): the chart is one Tab stop, the arrows walk its marks
 * (`data-chart-mark`, in page order), Home and End go to the ends, and the bubble
 * says the mark under the cursor. It starts on the mark marked `data-chart-start`
 * (today in a calendar), else on the first. The marks stay out of the accessibility tree,
 * where a table says the same to a screen reader, so the cursor is the chart's
 * own and not the focus: a few hundred squares are not a few hundred Tab stops.
 * A mark without a hint (a day outside the range) is stepped over.
 */
export function useChartCursor(
    root: Readonly<Ref<HTMLElement | null>>,
    steps: ChartSteps = IN_A_ROW,
): { onFocus: (event: FocusEvent) => void; onBlur: () => void; onKeydown: (event: KeyboardEvent) => void } {
    let cursor: number | null = null;

    const marks = (): Element[] => [...(root.value?.querySelectorAll('[data-chart-mark]') ?? [])];

    /** The first mark with a hint from `from` on, going by `step`. */
    function reachable(all: Element[], from: number, step: number): number | null {
        for (let index = from; index >= 0 && index < all.length; index += step) {
            if (hasTooltip(all[index]!)) {
                return index;
            }
        }

        return null;
    }

    function point(all: Element[], index: number): void {
        cursor = index;
        all.forEach((mark, at) => mark.toggleAttribute('data-chart-cursor', at === index));

        const mark = all[index]!;
        mark.scrollIntoView?.({ block: 'nearest', inline: 'nearest' });
        openTooltipOf(mark);
    }

    function onFocus(event: FocusEvent): void {
        // Keyboard focus only: a click on the chart is a pointer, which has the marks themselves.
        if (!(event.currentTarget as HTMLElement).matches(':focus-visible')) {
            return;
        }

        const all = marks();
        const marked = all.findIndex((mark) => mark.hasAttribute('data-chart-start'));
        const first = reachable(all, Math.max(0, marked), 1);

        if (first !== null) {
            point(all, first);
        }
    }

    function onBlur(): void {
        cursor = null;
        marks().forEach((mark) => mark.removeAttribute('data-chart-cursor'));
        hideTooltip();
    }

    function onKeydown(event: KeyboardEvent): void {
        // Only the chart's own stop: a control inside it (zoom buttons) keeps its keys.
        if (event.target !== event.currentTarget) {
            return;
        }

        const all = marks();
        const step = KEY_STEPS[event.key]?.(steps);
        let next: number | null = null;

        if (event.key === 'Home') {
            next = reachable(all, 0, 1);
        } else if (event.key === 'End') {
            next = reachable(all, all.length - 1, -1);
        } else if (step !== undefined) {
            next = cursor === null ? reachable(all, 0, 1) : reachable(all, cursor + step, step);
        } else {
            return;
        }

        // The arrows belong to the chart while it has the focus, at its edges too, where the page would scroll.
        event.preventDefault();

        if (next !== null) {
            point(all, next);
        }
    }

    return { onFocus, onBlur, onKeydown };
}
