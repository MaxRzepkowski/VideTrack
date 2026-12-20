import RecentlyViewed from '@/components/media/RecentlyViewed.vue';
import { useMediaTypes } from '@/test/factories';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

beforeEach(() => useMediaTypes());

describe('RecentlyViewed', () => {
    it('takes the reader and the cursor back to the top of the page', async () => {
        document.body.innerHTML = '<main id="content" tabindex="-1"></main>';
        const scroll = vi.spyOn(window, 'scrollTo').mockImplementation(() => undefined);
        const wrapper = mount(RecentlyViewed, {
            props: { title: 'Severance', type: 'show', items: [] },
            global: { stubs: { Link: { template: '<a><slot /></a>' } } },
            attachTo: document.body,
        });

        await wrapper
            .findAll('button')
            .find((button) => button.text().includes('Back to top'))
            ?.trigger('click');

        expect(scroll).toHaveBeenCalledWith(expect.objectContaining({ top: 0 }));
        expect(document.activeElement).toBe(document.getElementById('content'));
        wrapper.unmount();
        document.body.innerHTML = '';
    });
});
