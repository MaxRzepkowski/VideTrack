import VideosSection from '@/components/media/VideosSection.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonTexts, screen } from '@/test/dom';
import { video } from '@/test/factories';
import { nth } from '@/test/lists';
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

/** The videos on offer, by the name each tile shows. */
const titles = (wrapper: ReturnType<typeof mount>) => buttonTexts(wrapper);

describe('VideosSection', () => {
    it('offers the kinds present, in offer order, named in the reader’s language', () => {
        const wrapper = mount(VideosSection, {
            props: { videos: [video({ key: 'a', type: 'Featurette' }), video({ key: 'c', type: 'Teaser' })] },
        });

        expect(wrapper.findAll('option').map((option) => option.text())).toEqual(['Teaser', 'Featurette']);
    });

    it('shows the first kind on offer, newest first, the undated last', () => {
        const wrapper = mount(VideosSection, {
            props: {
                videos: [
                    video({ key: 'old', name: 'Old', publishedAt: '2015-01-01' }),
                    video({ key: 'undated', name: 'Undated' }),
                    video({ key: 'new', name: 'New', publishedAt: '2024-05-01' }),
                    video({ key: 'clip', name: 'Clip', type: 'Clip', publishedAt: '2025-01-01' }),
                ],
            },
        });

        expect(titles(wrapper)).toEqual(['New', 'Old', 'Undated']);
    });

    it('calls a video without a name by its kind', () => {
        const wrapper = mount(VideosSection, { props: { videos: [video({ key: 'nameless', name: null })] } });

        expect(titles(wrapper)).toEqual(['Trailer']);
    });

    it('switches to another kind from the select', async () => {
        const wrapper = mount(VideosSection, {
            props: { videos: [video({ key: 't', name: 'The trailer' }), video({ key: 'c', name: 'A clip', type: 'Clip' })] },
        });

        await wrapper.find('select').setValue('Clip');

        expect(titles(wrapper)).toEqual(['A clip']);
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const wrapper = mount(VideosSection, {
            props: {
                videos: [
                    video({ key: 'final', name: 'Official Trailer', publishedAt: '2024-05-01' }),
                    video({ key: 'first', name: 'Teaser Trailer', publishedAt: '2023-12-01' }),
                    video({ key: 'vimeo', site: 'Vimeo', name: 'Festival Trailer' }),
                    video({ key: 'clip', name: 'The Chase', type: 'Clip', publishedAt: '2024-05-10' }),
                    video({ key: 'bts', name: 'Making Of', type: 'Behind the Scenes' }),
                ],
            },
            attachTo: document.body,
        });

        await expectAccessible(wrapper);

        await nth(wrapper.findAll('section button'), 0).trigger('click');
        await flushPromises();

        await expectAccessible(screen().get('[role="dialog"]'));

        wrapper.unmount();
    });

    it('renders nothing for a title without videos', () => {
        const wrapper = mount(VideosSection, { props: { videos: [] } });

        expect(wrapper.find('section').exists()).toBe(false);
    });
});
