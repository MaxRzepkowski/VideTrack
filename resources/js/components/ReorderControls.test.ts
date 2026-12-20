import ReorderControls from '@/components/ReorderControls.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

describe('ReorderControls', () => {
    it('keeps a button at the end of the line where the cursor can rest, and moves nothing past the end', async () => {
        const wrapper = mount(ReorderControls, { props: { first: true, last: false }, attachTo: document.body });
        const top = wrapper.find('[aria-label="Move to top"]');

        expect(top.attributes('disabled')).toBeUndefined();
        expect(top.attributes('aria-disabled')).toBe('true');

        await top.trigger('click');
        await wrapper.find('[aria-label="Move up"]').trigger('click');

        expect(wrapper.emitted('edge')).toBeUndefined();
        expect(wrapper.emitted('move')).toBeUndefined();
        wrapper.unmount();
    });

    it('moves the card and gives the cursor back to the button that moved it', async () => {
        const wrapper = mount(ReorderControls, { props: { first: false, last: false }, attachTo: document.body });
        const down = wrapper.find('[aria-label="Move down"]');

        await down.trigger('click');
        await wrapper.vm.$nextTick();

        expect(wrapper.emitted('move')).toEqual([[1]]);
        expect(document.activeElement).toBe(down.element);
        wrapper.unmount();
    });
});
