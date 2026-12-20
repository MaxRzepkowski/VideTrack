import { vBusy } from '@/directives/busy';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

describe('v-busy', () => {
    it('answers as off while busy, keeps the cursor, and comes back once the work is done', async () => {
        const pressed = vi.fn();
        const wrapper = mount(
            {
                template: '<button type="button" v-busy="busy" @click="pressed">Run</button>',
                directives: { busy: vBusy },
                props: ['busy'],
                methods: { pressed },
            },
            { props: { busy: true }, attachTo: document.body },
        );
        const button = wrapper.find('button');
        (button.element as HTMLButtonElement).focus();

        await button.trigger('click');

        expect(pressed).not.toHaveBeenCalled();
        expect(button.attributes('aria-disabled')).toBe('true');
        expect(button.attributes('disabled')).toBeUndefined();
        expect(document.activeElement).toBe(button.element);

        await wrapper.setProps({ busy: false });
        await button.trigger('click');

        expect(pressed).toHaveBeenCalledTimes(1);
        expect(button.attributes('aria-busy')).toBeUndefined();
        wrapper.unmount();
    });

    it('does not send its form while busy', async () => {
        const sent = vi.fn();
        const wrapper = mount(
            {
                template: '<form @submit.prevent="sent"><button type="submit" v-busy="true">Save</button></form>',
                directives: { busy: vBusy },
                methods: { sent },
            },
            { attachTo: document.body },
        );

        await wrapper.find('button').trigger('click');

        expect(sent).not.toHaveBeenCalled();
        wrapper.unmount();
    });
});
