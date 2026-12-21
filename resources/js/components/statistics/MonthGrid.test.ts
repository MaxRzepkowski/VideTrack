import MonthGrid from '@/components/statistics/MonthGrid.vue';
import { hideTooltip, tooltip } from '@/lib/tooltip';
import { walkChart } from '@/test/chart';
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';

afterEach(() => {
    hideTooltip();
    document.body.innerHTML = '';
});

describe('MonthGrid', () => {
    it('lets the keyboard walk the months, a year a row down', async () => {
        const wrapper = mount(MonthGrid, {
            props: { months: { '2025-01': 2 }, years: [2025, 2026], legendLabel: 'Finished in a month' },
            attachTo: document.body,
        });
        const stop = wrapper.find('[role="group"]');

        expect(stop.attributes('aria-label')).toBe('Finished in a month');
        expect(await walkChart(wrapper)).toEqual(['January 2025: 2', 'February 2025: 0', null]);

        (stop.element as HTMLElement).blur();
        (stop.element as HTMLElement).focus();
        await stop.trigger('keydown', { key: 'ArrowDown' });
        expect(tooltip.value?.content).toBe('January 2026: 0');
    });
});
