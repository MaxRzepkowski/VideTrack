import InputError from '@/components/InputError.vue';
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

function form(errors: { name?: string; email?: string }) {
    return mount(
        {
            components: { InputError },
            props: ['errors'],
            template: `<form>
                <input id="name" aria-describedby="name-hint" /><InputError field="name" :message="errors.name" />
                <input id="email" /><InputError field="email" :message="errors.email" />
                <InputError :message="errors.form" />
            </form>`,
        },
        { props: { errors }, attachTo: document.body },
    );
}

describe('InputError', () => {
    it("marks its field invalid and described by the message, beside the field's own description", async () => {
        const wrapper = form({});
        const name = wrapper.find('#name');

        await wrapper.setProps({ errors: { name: 'Too short.' } });
        await flushPromises();

        expect(name.attributes('aria-invalid')).toBe('true');
        expect(name.attributes('aria-describedby')).toBe('name-hint name-error');
        expect(wrapper.find('#name-error').text()).toBe('Too short.');
        expect(wrapper.find('#name-error').attributes('role')).toBeUndefined();

        await wrapper.setProps({ errors: {} });
        await flushPromises();

        expect(name.attributes('aria-invalid')).toBeUndefined();
        expect(name.attributes('aria-describedby')).toBe('name-hint');
        wrapper.unmount();
    });

    it('takes the cursor to the first field a submit brought a message back for', async () => {
        const wrapper = form({});

        await wrapper.setProps({ errors: { email: 'Taken.', name: 'Too short.' } });
        await flushPromises();

        expect(document.activeElement).toBe(wrapper.find('#name').element);
        wrapper.unmount();
    });

    it('leaves the cursor alone for a message the field was shown with, and for another form on the page', async () => {
        const other = document.createElement('input');
        document.body.append(other);
        other.focus();
        const shown = form({ name: 'Too short.' });
        await flushPromises();

        expect(document.activeElement).toBe(other);
        expect(shown.find('#name').attributes('aria-invalid')).toBe('true');

        const second = mount(
            {
                components: { InputError },
                props: ['errors'],
                template: '<form><input id="city" /><InputError field="city" :message="errors.city" /></form>',
            },
            { props: { errors: {} }, attachTo: document.body },
        );
        await second.setProps({ errors: { city: 'Required.' } });
        await flushPromises();

        // The first form's leftover message does not pull the cursor away from the form that answered.
        expect(document.activeElement).toBe(second.find('#city').element);
        shown.unmount();
        second.unmount();
        other.remove();
    });

    it('speaks up on its own when the field it names is not on the page', () => {
        const wrapper = mount(InputError, { props: { field: 'nowhere', message: 'Required.' } });

        expect(wrapper.find('p').attributes('role')).toBe('alert');
    });

    it('takes the mark off its field when it goes', async () => {
        const wrapper = mount(
            {
                components: { InputError },
                props: ['shown'],
                template: '<form><input id="title" /><InputError v-if="shown" field="title" message="Required." /></form>',
            },
            { props: { shown: true }, attachTo: document.body },
        );
        await flushPromises();
        expect(wrapper.find('#title').attributes('aria-invalid')).toBe('true');

        await wrapper.setProps({ shown: false });
        await flushPromises();

        expect(wrapper.find('#title').attributes('aria-invalid')).toBeUndefined();
        expect(wrapper.find('#title').attributes('aria-describedby')).toBeUndefined();
        wrapper.unmount();
    });
});
