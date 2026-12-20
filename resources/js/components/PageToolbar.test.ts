import PageToolbar from '@/components/PageToolbar.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

describe('PageToolbar', () => {
    it('folds the panel once a field has had its say, and gives the cursor back to the button that opened it', async () => {
        const wrapper = mount(PageToolbar, {
            props: { filterCount: 0 },
            slots: { filters: '<select id="genre"><option value="">All</option><option value="drama">Drama</option></select>' },
            attachTo: document.body,
        });
        const button = wrapper.find('button[aria-expanded]');

        await button.trigger('click');
        await wrapper.find('#genre').setValue('drama');
        await wrapper.vm.$nextTick();

        expect(wrapper.find('#genre').exists()).toBe(false);
        expect(document.activeElement).toBe(button.element);
        wrapper.unmount();
    });

    it('says a new count once the controls change it, not the count the page came with', async () => {
        const wrapper = mount(PageToolbar, { props: { count: '12 titles' } });
        const status = () => wrapper.find('[role="status"]').text();

        expect(status()).toBe('');

        await wrapper.setProps({ count: '3 titles' });

        expect(status()).toBe('3 titles');
    });
});
