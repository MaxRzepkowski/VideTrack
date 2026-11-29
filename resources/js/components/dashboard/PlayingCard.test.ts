import PlayingCard from '@/components/dashboard/PlayingCard.vue';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { setPageProps } from '@/test/page';
import type { MediaSummary, PlayingEntry } from '@/types/media';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

const HADES = mediaSummary({ type: 'game', ref: 'g1', title: 'Hades', year: 2020 });
const DUNE = mediaSummary({ type: 'book', ref: 'b1', title: 'Dune', year: null, progressTotal: 400 });

function card(media: MediaSummary, progress: number | null, entryProgress: number | null = progress) {
    setPageProps({ userStates: { [`${media.type}:${media.ref}`]: userState({ status: 'in_progress', progress }) } });
    const entry: PlayingEntry = { media, progress: entryProgress, remainingShare: null, at: null };

    return mount(PlayingCard, {
        props: { entry },
        global: { stubs: { Link: false, MediaActionBar: true, CardBusyOverlay: true } },
    });
}

// The bar has no words of its own: its fill is how far through the title is.
const bar = (wrapper: ReturnType<typeof card>) => wrapper.find('[style*="width"]');

describe('PlayingCard', () => {
    it('captions a game with the hours played, without a bar to fill', () => {
        const wrapper = card(HADES, 90);

        expect(wrapper.text()).toContain('1.5h');
        expect(wrapper.text()).toContain('2020');
        expect(bar(wrapper).exists()).toBe(false);
    });

    it('fills the bar of a book as far as the page it is on', () => {
        const wrapper = card(DUNE, 100);

        expect(bar(wrapper).attributes('style')).toContain('width: 25%');
        expect(wrapper.text()).toContain('Page 100 of 400');
    });

    it('reads the counter from the latest answer, so one taken back reads as none', () => {
        expect(card(DUNE, null, 100).text()).toContain('No reading progress yet');
    });

    it('stands in for a year it does not know', () => {
        expect(card(DUNE, 10).text()).toContain('N/A');
    });
});
