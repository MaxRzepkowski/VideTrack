import { useFocusThroughSave } from '@/composables/useFocusThroughSave';
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { defineComponent, h, ref } from 'vue';

describe('useFocusThroughSave', () => {
    it('gives the field its cursor back once the save that took it away is over', async () => {
        const processing = ref(false);
        const wrapper = mount(
            defineComponent({
                setup() {
                    useFocusThroughSave(() => processing.value);

                    return () => h('fieldset', { disabled: processing.value }, [h('input', { id: 'name' })]);
                },
            }),
            { attachTo: document.body },
        );
        const input = wrapper.find('#name').element as HTMLInputElement;
        input.focus();

        processing.value = true;
        await flushPromises();
        input.blur();

        processing.value = false;
        await flushPromises();

        expect(document.activeElement).toBe(input);
        wrapper.unmount();
    });
});
