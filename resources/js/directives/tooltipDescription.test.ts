import { vTooltip } from '@/directives/tooltip';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

const Rate = {
    directives: { tooltip: vTooltip },
    props: { hint: { type: String, required: true } },
    template: '<button type="button" v-tooltip="hint">Rate</button>',
};

describe('v-tooltip as a description', () => {
    it('describes its control by a text that is there before any bubble opens', async () => {
        const wrapper = mount(Rate, { props: { hint: 'Rated 85% by its viewers' }, attachTo: document.body });
        const id = wrapper.find('button').attributes('aria-describedby');

        expect(id).toBeDefined();
        expect(document.getElementById(id as string)?.textContent).toBe('Rated 85% by its viewers');

        await wrapper.setProps({ hint: 'Not rated yet' });
        expect(document.getElementById(id as string)?.textContent).toBe('Not rated yet');

        wrapper.unmount();
        expect(document.getElementById(id as string)).toBeNull();
    });

    it("takes its text away when the hint goes, or becomes the control's own name", async () => {
        const wrapper = mount(Rate, { props: { hint: 'Rated 85% by its viewers' }, attachTo: document.body });
        const id = wrapper.find('button').attributes('aria-describedby') as string;

        await wrapper.setProps({ hint: '' });

        expect(wrapper.find('button').attributes('aria-describedby')).toBeUndefined();
        expect(document.getElementById(id)).toBeNull();
        wrapper.unmount();
    });
});
