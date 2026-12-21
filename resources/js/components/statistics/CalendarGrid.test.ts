import CalendarGrid from '@/components/statistics/CalendarGrid.vue';
import { calendarWeeks } from '@/lib/statisticsCharts';
import { hideTooltip } from '@/lib/tooltip';
import { walkChart } from '@/test/chart';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

function grid(from: string, to: string) {
    return mount(CalendarGrid, {
        props: { from, to, days: {}, firstWeekday: 1, color: () => 'var(--color-scale-1)', tooltip: () => '', label: 'Each day' },
        global: { directives: { tooltip: {} } },
    });
}

const weekOf = (from: string, to: string, day: string): number =>
    calendarWeeks(from, to, {}, 1).weeks.findIndex((week) => week.some((cell) => cell.day === day));

const latest = (wrapper: ReturnType<typeof grid>): number =>
    wrapper.findAll('.mt-1.flex > div').findIndex((week) => week.attributes('data-latest-week') !== undefined);

describe('CalendarGrid', () => {
    it("opens on today's week, not on the empty weeks the year still has", () => {
        // The clock stands at 2026-10-10.
        expect(latest(grid('2026-01-01', '2026-12-31'))).toBe(weekOf('2026-01-01', '2026-12-31', '2026-10-10'));
    });

    it('opens on the last week of a period that is over', () => {
        expect(latest(grid('2025-01-01', '2025-12-31'))).toBe(weekOf('2025-01-01', '2025-12-31', '2025-12-31'));
    });
});

describe('CalendarGrid from the keyboard', () => {
    it('starts on the latest day up to today and steps a week to the side', async () => {
        const wrapper = mount(CalendarGrid, {
            props: {
                from: '2026-09-01',
                to: '2026-10-31',
                days: {},
                firstWeekday: 1,
                color: () => 'var(--color-scale-1)',
                tooltip: (day: string) => day,
                label: 'Each day',
            },
            attachTo: document.body,
        });

        // The clock stands at 2026-10-10.
        expect(await walkChart(wrapper)).toEqual(['2026-10-10', '2026-10-17', null]);

        hideTooltip();
        wrapper.unmount();
    });
});
