import BackTrail from '@/components/BackTrail.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

describe('BackTrail', () => {
    it('leads back to one page with nothing beside it', () => {
        const wrapper = mount(BackTrail, { props: { levels: [{ label: 'Notifications', href: '/notifications' }] } });

        expect(wrapper.find('nav').attributes('aria-label')).toBe('The way back');
        expect(wrapper.find('a').attributes('href')).toBe('/notifications');
        expect(wrapper.findAll('span')).toHaveLength(0);
    });

    it('sets the pages apart with a line, farthest first', () => {
        const wrapper = mount(BackTrail, {
            props: {
                levels: [
                    { label: 'Suggestions', href: '/suggestions' },
                    { label: 'Missing from collections', href: '/suggestions/missing' },
                ],
            },
        });

        expect(wrapper.findAll('a').map((link) => link.text())).toEqual(['Suggestions', 'Missing from collections']);
        expect(wrapper.findAll('span[aria-hidden="true"]')).toHaveLength(1);
    });
});
