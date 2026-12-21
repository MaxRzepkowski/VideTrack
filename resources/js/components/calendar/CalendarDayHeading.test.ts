import CalendarDayHeading from '@/components/calendar/CalendarDayHeading.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

describe('CalendarDayHeading', () => {
    it('is a heading a screen reader can jump between days by, under the section the days sit in', () => {
        const heading = mount(CalendarDayHeading, { props: { label: 'Today', date: 'Sat, Oct 10' } }).find('h3');

        expect(heading.exists()).toBe(true);
        expect(heading.text()).toContain('Today');
        expect(heading.text()).toContain('Sat, Oct 10');
    });
});
