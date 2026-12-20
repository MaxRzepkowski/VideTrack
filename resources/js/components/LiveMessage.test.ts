import LiveMessage from '@/components/LiveMessage.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

describe('LiveMessage', () => {
    it('stays in the page, out of sight while empty, and says what it gets', async () => {
        const wrapper = mount(LiveMessage, { props: { message: null, urgent: true }, attrs: { class: 'text-danger' } });

        expect(wrapper.attributes('role')).toBe('alert');
        expect(wrapper.classes()).toContain('sr-only');

        await wrapper.setProps({ message: 'The code expired.' });

        expect(wrapper.classes()).not.toContain('sr-only');
        expect(wrapper.classes()).toContain('text-danger');
        expect(wrapper.text()).toBe('The code expired.');
    });

    it('is a polite status unless urgent', () => {
        expect(mount(LiveMessage, { props: { message: 'Sent.' } }).attributes('role')).toBe('status');
    });
});
