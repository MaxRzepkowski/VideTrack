import UserPill from '@/components/users/UserPill.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

describe('UserPill', () => {
    it('leads to the profile of whoever it names', () => {
        const wrapper = mount(UserPill, { props: { name: 'Alex Doe', avatar: '/avatars/alex.jpg', href: '/user/alex' } });

        expect(wrapper.find('a').attributes('href')).toBe('/user/alex');
        expect(wrapper.text()).toBe('Alex Doe');
        expect(wrapper.find('img').attributes('src')).toBe('/avatars/alex.jpg');
    });

    it('is no link where there is no profile to open', () => {
        const wrapper = mount(UserPill, { props: { name: 'VideTrack' } });

        expect(wrapper.find('a').exists()).toBe(false);
        expect(wrapper.text()).toContain('VideTrack');
    });
});
