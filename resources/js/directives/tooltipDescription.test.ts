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

    it('says nothing more when the name already holds the hint, but keeps a line it does not', () => {
        const Remove = {
            directives: { tooltip: vTooltip },
            props: { hint: { type: String, required: true } },
            template: '<button type="button" v-tooltip="hint" aria-label="Remove this play: Dune">x</button>',
        };
        const bare = mount(Remove, { props: { hint: 'Remove this play' }, attachTo: document.body });

        expect(bare.find('button').attributes('aria-describedby')).toBeUndefined();
        bare.unmount();

        const more = mount(Remove, { props: { hint: 'Remove this play\nWatched on Oct 9' }, attachTo: document.body });
        const id = more.find('button').attributes('aria-describedby') as string;

        expect(document.getElementById(id)?.textContent).toBe('Watched on Oct 9');
        more.unmount();
    });
});
