import { useEscapeCloses } from '@/composables/useEscapeCloses';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref } from 'vue';

function host(initiallyOpen: boolean, onClose: () => void = () => undefined) {
    const open = ref(initiallyOpen);
    const wrapper = mount(
        defineComponent({
            setup() {
                useEscapeCloses(open, () => {
                    onClose();
                    open.value = false;
                });

                return () => h('p');
            },
        }),
    );

    return { open, wrapper };
}

const press = (key: string) => document.dispatchEvent(new KeyboardEvent('keydown', { key }));

describe('useEscapeCloses', () => {
    it('closes an open box on Escape wherever the focus is, and only on Escape', () => {
        const { open, wrapper } = host(true);

        press('Enter');
        expect(open.value).toBe(true);

        press('Escape');
        expect(open.value).toBe(false);
        wrapper.unmount();
    });

    it('listens neither while the box is closed nor once the page is gone', () => {
        const close = vi.fn();
        const closed = host(false, close);
        const gone = host(true, close);
        gone.wrapper.unmount();

        press('Escape');

        expect(close).not.toHaveBeenCalled();
        expect(gone.open.value).toBe(true);
        closed.wrapper.unmount();
    });
});
