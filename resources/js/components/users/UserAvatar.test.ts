import UserAvatar from '@/components/users/UserAvatar.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

describe('UserAvatar', () => {
    it('shows the picture as decoration, at the size it is drawn', () => {
        const wrapper = mount(UserAvatar, { props: { name: 'Alex Doe', avatar: '/avatars/alex.jpg', size: 'card' } });

        expect(wrapper.find('img').attributes()).toMatchObject({ src: '/avatars/alex.jpg', alt: '', width: '56', height: '56', loading: 'lazy' });
        expect(wrapper.text()).toBe('');
    });

    it('shows the initials without a picture, for the eye alone', () => {
        const wrapper = mount(UserAvatar, { props: { name: 'Alex Doe', avatar: null, size: 'pill' } });

        expect(wrapper.find('img').exists()).toBe(false);
        expect(wrapper.find('[aria-hidden="true"]').text()).toBe('AD');
    });
});
