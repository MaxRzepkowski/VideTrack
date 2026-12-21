import LiveBadge from '@/components/events/LiveBadge.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

describe('LiveBadge', () => {
    it('beats only for those who have not asked for less motion, and keeps its dot for them', () => {
        const badge = mount(LiveBadge);
        const animated = badge.findAll('span').filter((span) => span.classes().some((name) => name.includes('animate-')));

        expect(animated.map((span) => span.classes().filter((name) => name.includes('animate-')))).toEqual([['motion-safe:animate-ping']]);
        expect(badge.findAll('.bg-live')).toHaveLength(2);
        expect(badge.text()).toBe('Live');
    });
});
