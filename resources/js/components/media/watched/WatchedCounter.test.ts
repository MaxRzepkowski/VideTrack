import WatchedCounter from '@/components/media/watched/WatchedCounter.vue';
import { buttonNamed } from '@/test/dom';
import { mediaSummary, useMediaTypes } from '@/test/factories';
import { mount } from '@vue/test-utils';
import { beforeEach, expect, it } from 'vitest';

beforeEach(() => {
    useMediaTypes();
});

function counter(total: number | null, amount = 0) {
    const wrapper = mount(WatchedCounter, {
        props: {
            media: mediaSummary({ type: 'manga', progressTotal: total }),
            adding: false,
            modelValue: amount,
            'onUpdate:modelValue': (value) => void wrapper.setProps({ modelValue: value }),
        },
    });

    return wrapper;
}

it.each([
    [1, 0, 0],
    [1, 75, 0],
    [1, 99, 0],
    [1, 100, 1],
    [2, 75, 1],
    [2, 99, 1],
    [2, 100, 2],
    [10, 99, 9],
    [10, 36, 4],
])('keeps the typed percentage on a %i chapter title (%i percent gives %i)', async (total, typed, chapter) => {
    const wrapper = counter(total);
    await buttonNamed(wrapper, 'Percent').trigger('click');
    const field = wrapper.get<HTMLInputElement>('input[type="number"]');
    await field.setValue(String(typed));

    expect(field.element.value).toBe(String(typed));
    expect(wrapper.get<HTMLInputElement>('input[type="range"]').element.value).toBe(String(chapter));
    expect(wrapper.props('modelValue')).toBe(chapter);
});

it('does not show a rounded hundred percent before the last chapter', async () => {
    const wrapper = counter(400, 399);
    await buttonNamed(wrapper, 'Percent').trigger('click');
    expect(wrapper.get<HTMLInputElement>('input[type="number"]').element.value).toBe('99');
});

it('offers only the chapter field without a known total', () => {
    const wrapper = counter(null);
    expect(wrapper.find('input[type="range"]').exists()).toBe(false);
    expect(wrapper.find('button').exists()).toBe(false);
});
