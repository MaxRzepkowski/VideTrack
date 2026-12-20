import { vAutofocus } from '@/directives/autofocus';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

describe('v-autofocus', () => {
    it('puts the cursor in the field when it appears', () => {
        const wrapper = mount(
            { template: '<div><input id="first" /><input id="second" v-autofocus /></div>', directives: { autofocus: vAutofocus } },
            { attachTo: document.body },
        );

        expect(document.activeElement?.id).toBe('second');
        wrapper.unmount();
    });
});
