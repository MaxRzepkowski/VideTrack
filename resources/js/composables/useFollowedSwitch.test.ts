import { useFollowedSwitch } from '@/composables/useFollowedSwitch';
import { useForm } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { defineComponent, nextTick, ref } from 'vue';

function followed(on: boolean) {
    const server = ref(on);
    const form = useForm({ label: 'Kitchen', enabled: on });

    mount(
        defineComponent({
            setup() {
                useFollowedSwitch(form, 'enabled', () => server.value);

                return () => null;
            },
        }),
    );

    return { form, server };
}

describe('useFollowedSwitch', () => {
    it('takes what the server holds, with nothing left to save', async () => {
        const { form, server } = followed(true);

        server.value = false;
        await nextTick();
        await nextTick();

        expect(form.enabled).toBe(false);
        expect(form.isDirty).toBe(false);
    });

    it('has nothing left to save once the server makes the change the user was about to', async () => {
        const { form, server } = followed(true);
        form.enabled = false;
        await nextTick();
        expect(form.isDirty).toBe(true);

        server.value = false;
        await nextTick();
        await nextTick();

        expect(form.isDirty).toBe(false);
    });

    it('keeps the rest of the form as it is being changed', async () => {
        const { form, server } = followed(true);
        form.label = 'Bedroom';

        server.value = false;
        await nextTick();
        await nextTick();

        expect(form.label).toBe('Bedroom');
        expect(form.isDirty).toBe(true);
    });
});
