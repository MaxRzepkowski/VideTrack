import MakersCard from '@/components/statistics/MakersCard.vue';
import { mediaSummary, useMediaTypes } from '@/test/factories';
import { setPageProps } from '@/test/page';
import type { MakerTally, RatedTitle } from '@/types/generated';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => {
    useMediaTypes();
    setPageProps({});
});

const title = (name: string, rating: number | null, communityRating: number | null, year: number | null = 2020): RatedTitle => ({
    media: mediaSummary({ type: 'show', ref: name, title: name, year, posterPath: year === null ? null : `/${name}.jpg`, communityRating }),
    rating,
});

const makers: MakerTally[] = [
    { creator: { name: 'Showcase', kind: 'network', ref: '49', provider: 'tmdb', logoPath: null }, titles: 3, best: [0] },
    { creator: { name: 'Harbourside', kind: 'network', ref: null, provider: null, logoPath: null }, titles: 1, best: [1, 2] },
];

const mountCard = (options: { attachTo?: HTMLElement } = {}) =>
    mount(MakersCard, {
        ...options,
        props: {
            makers,
            titles: [title('Harbour Lights', 9, 7.4), title('Quiet Coast', null, 8.25), title('Unseen Pilot', null, null, null)],
            kind: 'network',
            type: 'show',
            period: '2025',
            scope: 'shows',
        },
        global: { stubs: { Link: { props: ['href'], template: '<a :href="href"><slot /></a>' } } },
    });

describe('MakersCard', () => {
    it('speaks of the largest maker first, with its page and its best rated titles', () => {
        const wrapper = mountCard();
        const text = wrapper.text();

        expect(text).toContain('Best rated: Showcase');
        expect(text).toContain('Harbour Lights');
        expect(text).toContain('Your rating');
        expect(wrapper.find('a[href*="49"]').text()).toBe('Network page');
    });

    it('puts a clicked bubble in the panel, without a page link where the maker has none', async () => {
        const wrapper = mountCard();

        await wrapper.findAll('button[aria-pressed]')[1]!.trigger('click');

        expect(wrapper.text()).toContain('Best rated: Harbourside');
        expect(wrapper.text()).toContain('Quiet Coast');
        expect(wrapper.text()).toContain('Everyone else');
        expect(wrapper.text()).toContain('Unseen Pilot');
        expect(wrapper.findAll('ol img')).toHaveLength(1);
        expect(wrapper.text()).not.toContain('Network page');
        expect(wrapper.findAll('button[aria-pressed="true"]')).toHaveLength(1);
    });
});

describe('MakersCard from the keyboard', () => {
    const stops = (wrapper: ReturnType<typeof mountCard>) => wrapper.findAll('button[data-bubble]').map((bubble) => bubble.attributes('tabindex'));

    it('is one Tab stop, on the largest bubble until another is chosen', async () => {
        const wrapper = mountCard();

        expect(stops(wrapper)).toEqual(['0', '-1']);

        await wrapper.findAll('button[data-bubble]')[1]!.trigger('click');

        expect(stops(wrapper)).toEqual(['-1', '0']);
    });

    it('starts again on the largest bubble when the makers change', async () => {
        const wrapper = mountCard();

        await wrapper.findAll('button[data-bubble]')[1]!.trigger('click');
        await wrapper.setProps({ makers: [...makers] });

        expect(stops(wrapper)).toEqual(['0', '-1']);
        expect(wrapper.text()).toContain('Best rated: Showcase');
    });

    it('leaves the stop to the first bubble in sight when its own is zoomed out of it', async () => {
        const many: MakerTally[] = Array.from({ length: 30 }, (_, index) => ({
            creator: { name: `Network ${index}`, kind: 'network', ref: null, provider: null, logoPath: null },
            titles: 30 - index,
            best: [],
        }));
        const wrapper = mountCard();
        await wrapper.setProps({ makers: many });

        const bubbles = wrapper.findAll('button[data-bubble]');
        await bubbles[bubbles.length - 1]!.trigger('click');

        const zoomIn = wrapper.find('button[aria-label="Zoom in"]');
        for (let step = 0; step < 6; step++) {
            await zoomIn.trigger('click');
        }

        const drawn = stops(wrapper);

        expect(drawn.length).toBeLessThan(many.length);
        expect(drawn.filter((tabindex) => tabindex === '0')).toHaveLength(1);
        expect(drawn[0]).toBe('0');
    });

    it('walks the bubbles with the arrows, the panel changing only on a press', async () => {
        const wrapper = mountCard({ attachTo: document.body });
        const [largest, other] = wrapper.findAll('button[data-bubble]');

        await largest!.trigger('keydown', { key: 'ArrowRight' });

        expect(document.activeElement).toBe(other!.element);
        expect(stops(wrapper)).toEqual(['-1', '0']);
        expect(wrapper.text()).toContain('Best rated: Showcase');

        await other!.trigger('keydown', { key: 'ArrowRight' });
        expect(document.activeElement).toBe(other!.element);

        await other!.trigger('keydown', { key: 'Home' });
        expect(document.activeElement).toBe(largest!.element);

        await largest!.trigger('keydown', { key: 'End' });
        expect(document.activeElement).toBe(other!.element);

        await other!.trigger('keydown', { key: 'ArrowUp' });
        expect(document.activeElement).toBe(largest!.element);

        wrapper.unmount();
    });
});
