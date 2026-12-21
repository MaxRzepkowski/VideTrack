import ExactTime from '@/components/ExactTime.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

describe('ExactTime', () => {
    it('says the moment relative to now, gives its exact time to the keyboard as well as the pointer', () => {
        const time = mount(ExactTime, { props: { at: '2026-10-10T10:00:00Z' }, attachTo: document.body }).find('time');
        const exact = document.getElementById(time.attributes('aria-describedby') ?? '')?.textContent;

        expect(time.text()).toBe('2 hours ago');
        expect(time.attributes('datetime')).toBe('2026-10-10T10:00:00Z');
        expect(time.attributes('tabindex')).toBe('0');
        expect(exact).toContain('2026');
    });

    it('keeps a sentence holding the moment', () => {
        const time = mount(ExactTime, { props: { at: '2026-10-10T10:00:00Z' }, slots: { default: 'Last run 2 hours ago' } }).find('time');

        expect(time.text()).toBe('Last run 2 hours ago');
    });
});
