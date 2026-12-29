import MetaLine from '@/components/MetaLine.vue';
import ComicCreators from '@/components/media/ComicCreators.vue';
import { buttonNamed } from '@/test/dom';
import { mount } from '@vue/test-utils';
import { expect, it } from 'vitest';

it('keeps repeated issue numbers, decimals and notes together after the name', () => {
    const groups = { Writers: ['One #1-3, #5, 6, 8 (TOT 6)', 'Two #34.1'], Artists: ['Three'] };
    const wrapper = mount(ComicCreators, { props: { groups } });
    expect(wrapper.findAllComponents(MetaLine).map((line) => line.props('parts'))).toEqual([
        ['One', '#1-3, #5, 6, 8 (TOT 6)'],
        ['Two', '#34.1'],
        ['Three'],
    ]);
    expect(wrapper.find('button').exists()).toBe(false);
    expect(wrapper.find('.line-clamp-2').exists()).toBe(false);
});

it('uses one toggle for all roles and their full ranges', async () => {
    const groups = {
        Writers: ['One #1-2, 4, 6, 10, 21, 33', 'Two', 'Three', 'Four', 'Five'],
        Artists: ['A', 'B', 'C', 'D', 'E', 'F'],
        Inkers: ['G', 'H', 'I', 'J', 'K'],
    };
    const wrapper = mount(ComicCreators, { props: { groups } });
    const counts = () => wrapper.findAll('ul').map((list) => list.findAll('li').length);
    expect(counts()).toEqual([4, 4, 4]);
    expect(wrapper.findAll('button')).toHaveLength(1);
    await buttonNamed(wrapper, 'Show 4 more').trigger('click');
    expect(counts()).toEqual([5, 6, 5]);
    expect(wrapper.get('li').classes()).not.toContain('line-clamp-2');
    expect(wrapper.get('li').text()).toContain('#1-2, 4, 6, 10, 21, 33');
    await buttonNamed(wrapper, 'Show fewer').trigger('click');
    expect(wrapper.get('li').classes()).toContain('line-clamp-2');
    expect(counts()).toEqual([4, 4, 4]);
});
