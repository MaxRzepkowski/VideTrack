import ListStatistics from '@/components/lists/ListStatistics.vue';
import type { TooltipContent } from '@/lib/tooltip';
import type { ListStatisticsData, ListUnitTotal } from '@/types/media';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import type { Directive } from 'vue';

const stats = (overrides: Partial<ListStatisticsData> = {}): ListStatisticsData => ({
    itemCount: 10,
    types: [],
    trackableCount: 10,
    completedCount: 4,
    inProgressCount: 0,
    droppedCount: 0,
    upcomingCount: 0,
    totals: [],
    ...overrides,
});

function progress(data: ListStatisticsData): string | undefined {
    return mount(ListStatistics, { props: { stats: data }, global: { directives: { tooltip: {} } } })
        .findAll('dd')
        .at(-1)
        ?.text();
}

describe('the progress of a list', () => {
    it('runs over every position that can be finished', () => {
        expect(progress(stats())).toBe('40%');
    });

    it('leaves out what is not out yet', () => {
        expect(progress(stats({ upcomingCount: 2 }))).toBe('50%');
    });

    it('has no number while nothing is out', () => {
        expect(progress(stats({ completedCount: 0, upcomingCount: 10 }))).toBe('–');
    });
});

const total = (overrides: Partial<ListUnitTotal> = {}): ListUnitTotal => ({
    unit: 'minutes',
    estimated: false,
    amount: 3000,
    behindAmount: 0,
    remainingAmount: 0,
    itemsCounted: 5,
    itemsTotal: 5,
    ...overrides,
});

/**
 * Each chip as the user reads it: its name for a screen reader, its number,
 * and what its hover says. The hover's content is handed to the tooltip
 * directive, which this records instead of drawing a bubble.
 */
function chips(data: ListStatisticsData): { label: string; value: string; hint: TooltipContent | null }[] {
    const hints = new WeakMap<Element, TooltipContent | null>();
    const record: Directive<Element, TooltipContent | null> = {
        mounted: (el, binding) => void hints.set(el, binding.value),
        updated: (el, binding) => void hints.set(el, binding.value),
    };

    return mount(ListStatistics, { props: { stats: data }, global: { directives: { tooltip: record } } })
        .findAll('dl > div')
        .map((chip) => ({ label: chip.find('dt').text(), value: chip.find('dd').text(), hint: hints.get(chip.element) ?? null }));
}

const chip = (data: ListStatisticsData, label: string) => {
    const found = chips(data).find((candidate) => candidate.label === label);

    if (found === undefined) {
        throw new Error(`No "${label}" chip.`);
    }

    return found;
};

describe('the size of a list', () => {
    it('counts the positions, breaking them down by type on hover', () => {
        expect(
            chip(
                stats({
                    types: [
                        { type: 'movie', count: 7 },
                        { type: 'show', count: 3 },
                    ],
                }),
                'Item count',
            ),
        ).toEqual({
            label: 'Item count',
            value: '10',
            hint: [
                { label: 'Movies', value: '7' },
                { label: 'Shows', value: '3' },
            ],
        });
        expect(chip(stats(), 'Item count').hint).toBeNull();
    });

    it('sums the runtime, saying how much is behind the viewer and how much is left', () => {
        const runtime = chip(stats({ totals: [total({ amount: 3000, behindAmount: 600, remainingAmount: 2400 })] }), 'Total runtime');

        expect(runtime.value).toBe('2d 2h');
        expect(runtime.hint).toEqual([
            { label: 'Left to finish', value: '1 day 16 hours' },
            { label: 'Behind you', value: '10 hours' },
        ]);
    });

    it("marks a game's hours as the providers' estimate, not a measurement", () => {
        const playtime = chip(stats({ totals: [total({ estimated: true, amount: 600 })] }), 'Estimated playtime');

        expect(playtime.value).toBe('≈ 10h 0min');
        expect(playtime.hint).toEqual([{ label: 'Estimated', value: 'Average completion time' }]);
    });

    it('counts pages for books, and says how much of the shelf the total speaks for', () => {
        const pages = chip(stats({ totals: [total({ unit: 'pages', amount: 1200, itemsCounted: 3, itemsTotal: 5 })] }), 'Total pages');

        expect(pages.value).toContain('1,200');
        expect(pages.hint).toEqual([{ label: 'Counted from', value: '3 of 5 positions' }]);
    });
});

describe('what the progress says on hover', () => {
    it('names what is finished, under way, dropped and not out yet', () => {
        expect(chip(stats({ inProgressCount: 2, droppedCount: 1, upcomingCount: 2 }), 'Progress').hint).toEqual([
            { label: 'Finished', value: '4 of 8 (50%)' },
            { label: 'In progress', value: '2' },
            { label: 'Dropped', value: '1' },
            { label: 'Not out yet, not counted', value: '2' },
        ]);
    });

    it('still says what is not out yet while there is no percentage', () => {
        expect(chip(stats({ completedCount: 0, upcomingCount: 10 }), 'Progress').hint).toEqual([{ label: 'Not out yet, not counted', value: '10' }]);
    });
});
