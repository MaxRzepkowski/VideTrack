import ChartStop from '@/components/statistics/ChartStop.vue';
import { hideTooltip } from '@/lib/tooltip';
import { walkChart } from '@/test/chart';
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';

afterEach(() => {
    hideTooltip();
    document.body.innerHTML = '';
});

const chart = (steps?: { right: number; down: number }) =>
    mount(ChartStop, {
        props: { label: 'By month', steps },
        slots: {
            default: `<span v-tooltip="'June: 3'" data-chart-mark /><span v-tooltip="'July: 5'" data-chart-mark /><span v-tooltip="'August: 1'" data-chart-mark />`,
        },
        attachTo: document.body,
    });

describe('ChartStop', () => {
    it('is one named stop for the keyboard, whose arrows walk the marks inside it', async () => {
        const wrapper = chart();

        expect(wrapper.attributes()).toMatchObject({ role: 'group', tabindex: '0', 'aria-label': 'By month' });
        expect(await walkChart(wrapper)).toEqual(['June: 3', 'July: 5', null]);
    });

    it('steps through a grid as it is told', async () => {
        expect(await walkChart(chart({ right: 2, down: 1 }))).toEqual(['June: 3', 'August: 1', null]);
    });
});
