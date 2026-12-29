import CompletedPlayingCard from '@/components/dashboard/CompletedPlayingCard.vue';
import { useMediaModals } from '@/composables/useMediaModals';
import { mediaSummary, useMediaTypes } from '@/test/factories';
import type { MediaSummary } from '@/types/media';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => {
    useMediaTypes();
    useMediaModals().close();
});

const DUNE = mediaSummary({ type: 'book', ref: 'b1', title: 'Dune', year: 1965, progressTotal: 400 });
const HADES = mediaSummary({ type: 'game', ref: 'g1', title: 'Hades', year: 2020 });

const card = (media: MediaSummary, amount: number) =>
    mount(CompletedPlayingCard, { props: { entry: { media, amount } }, global: { stubs: { CardBusyOverlay: true } } });

describe('CompletedPlayingCard', () => {
    it('reads a finished book to its last page, with the bar full', () => {
        const wrapper = card(DUNE, 400);

        expect(wrapper.text()).toContain('Completed');
        expect(wrapper.text()).toContain('Page 400 of 400');
        expect(wrapper.find('[style*="width"]').attributes('style')).toContain('width: 100%');
    });

    it('captions a finished game with its hours, without a bar', () => {
        const wrapper = card(HADES, 600);

        expect(wrapper.text()).toContain('10h');
        expect(wrapper.find('[style*="width"]').exists()).toBe(false);
    });

    it('opens the rating for the title it stands for', async () => {
        await card(DUNE, 400).get('button').trigger('click');

        expect(useMediaModals().modals.rate).toEqual(DUNE);
    });
});

it('offers a rating for the finished series without a book counter', async () => {
    const media = mediaSummary({ type: 'comic', ref: '42', progressTotal: 4 });
    const wrapper = mount(CompletedPlayingCard, {
        props: { entry: { media, amount: null } },
        global: { stubs: { CardBusyOverlay: true } },
    });
    expect(wrapper.text()).toContain('Completed');
    expect(wrapper.find('[style*="width"]').exists()).toBe(false);
    await wrapper.get('button').trigger('click');
    expect(useMediaModals().modals.rate).toEqual(media);
});
