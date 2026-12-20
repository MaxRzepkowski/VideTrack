import { Button } from '@/components/ui/button';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

describe('Button', () => {
    it('answers nothing while busy and keeps the cursor, then answers again', async () => {
        const pressed = vi.fn();
        const wrapper = mount(Button, { props: { busy: true }, attrs: { onClick: pressed }, slots: { default: 'Run now' }, attachTo: document.body });
        (wrapper.element as HTMLButtonElement).focus();

        await wrapper.trigger('click');

        expect(pressed).not.toHaveBeenCalled();
        expect(wrapper.attributes('aria-busy')).toBe('true');
        expect(wrapper.attributes('disabled')).toBeUndefined();
        expect(document.activeElement).toBe(wrapper.element);

        await wrapper.setProps({ busy: false });
        await wrapper.trigger('click');

        expect(pressed).toHaveBeenCalledTimes(1);
        wrapper.unmount();
    });
});
