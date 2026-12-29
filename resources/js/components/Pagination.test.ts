import Pagination from '@/components/Pagination.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

function pager(currentPage: number, totalPages: number) {
    return mount(Pagination, { props: { currentPage, totalPages } });
}

/** What the pager reads like: page numbers, `…` for a gap. */
const labels = (wrapper: ReturnType<typeof pager>) =>
    wrapper
        .findAll('button:not([aria-label]), span')
        .map((element) => element.text())
        .filter((text) => text !== '');

describe('Pagination', () => {
    it('is not drawn for a single page', () => {
        expect(pager(1, 1).find('nav').exists()).toBe(false);
    });

    it('lists every page of a short run', () => {
        expect(labels(pager(2, 5))).toEqual(['1', '2', '3', '4', '5']);
    });

    it('keeps the first, the last and a window around the current page of a long run', () => {
        expect(labels(pager(1, 20))).toEqual(['1', '2', '…', '20']);
        expect(labels(pager(10, 20))).toEqual(['1', '…', '9', '10', '11', '…', '20']);
        expect(labels(pager(20, 20))).toEqual(['1', '…', '19', '20']);
    });

    it('asks for a neighbouring page, never the current one or one past the ends', async () => {
        const wrapper = pager(1, 3);

        await wrapper.find('button[aria-label="Previous"]').trigger('click');
        await wrapper.find('button[aria-current="page"]').trigger('click');
        await wrapper.find('button[aria-label="Next"]').trigger('click');
        await wrapper
            .findAll('button')
            .find((button) => button.text() === '3')
            ?.trigger('click');

        expect(wrapper.emitted('goto')).toEqual([[2], [3]]);
    });

    it('takes the cursor to the start of the results once the asked-for page is in', async () => {
        const wrapper = mount(
            {
                components: { Pagination },
                template: '<div data-results tabindex="-1"><Pagination :current-page="page" :total-pages="5" @goto="page = $event" /></div>',
                data: () => ({ page: 1 }),
            },
            { attachTo: document.body },
        );

        await wrapper.find('button[aria-label="Next"]').trigger('click');
        await wrapper.vm.$nextTick();
        await wrapper.vm.$nextTick();

        expect(document.activeElement).toBe(wrapper.find('[data-results]').element);
        wrapper.unmount();
    });
});

it('offers only arrows and a direct page jump in compact mode', async () => {
    const wrapper = mount(Pagination, { props: { currentPage: 5, totalPages: 1274, compact: true } });
    expect(wrapper.findAll('button')).toHaveLength(2);
    const input = wrapper.get('input');
    expect(input.element.value).toBe('5');
    for (const value of ['0', '1275', '1.1', 'oops', '5', '1274']) {
        await input.setValue(value);
        await input.trigger('keydown.enter');
    }
    expect(wrapper.emitted('goto')).toEqual([[1274]]);
    await wrapper.setProps({ currentPage: 1274 });
    expect(input.element.value).toBe('1274');
    expect(wrapper.get('button[aria-label="Next"]').attributes('disabled')).toBeDefined();
    await input.setValue('2');
    await input.trigger('blur');
    expect(input.element.value).toBe('1274');
});
