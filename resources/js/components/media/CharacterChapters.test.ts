import CharacterChapters from '@/components/media/CharacterChapters.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed } from '@/test/dom';
import { mount } from '@vue/test-utils';
import { expect, it } from 'vitest';

it('expands the illustrated biography inline with a single control and keeps local links', { timeout: AXE_TIMEOUT }, async () => {
    const parts = [{ text: 'Friend', characterRef: '9', issueId: null, comicRef: null, heading: null }];
    const wrapper = mount(CharacterChapters, {
        props: {
            summary: 'Introduction',
            illustrations: { Origin: 'https://example.test/portrait.jpg' },
            sections: { Origin: parts, Creation: parts, Powers: parts },
        },
    });
    expect(wrapper.get('img').attributes('src')).toBe('https://example.test/portrait.jpg');
    expect(wrapper.findAll('button')).toHaveLength(1);
    expect(wrapper.text()).not.toContain('Powers');
    await buttonNamed(wrapper, 'Show more').trigger('click');
    expect(wrapper.get('article').text()).toContain('Powers');
    expect(wrapper.get('a[href="/characters.details/9"]').text()).toBe('Friend');
    await expectAccessible(wrapper);
    await buttonNamed(wrapper, 'Show less').trigger('click');
    expect(wrapper.text()).not.toContain('Powers');
});

it('does not fold a short summary', () => {
    const wrapper = mount(CharacterChapters, { props: { summary: 'Introduction', illustrations: {}, sections: {} } });
    expect(wrapper.text()).toBe('Introduction');
    expect(wrapper.find('button').exists()).toBe(false);
});
