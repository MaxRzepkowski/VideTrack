import CompletedPlayingCard from '@/components/dashboard/CompletedPlayingCard.vue';
import CompletedShowCard from '@/components/dashboard/CompletedShowCard.vue';
import PlayingCard from '@/components/dashboard/PlayingCard.vue';
import UpNextCard from '@/components/dashboard/UpNextCard.vue';
import CollectionCard from '@/components/media/CollectionCard.vue';
import CreatorCard from '@/components/media/CreatorCard.vue';
import MediaCard from '@/components/media/MediaCard.vue';
import SubjectCard from '@/components/suggestions/SubjectCard.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { mediaSummary, upNextEntry, useMediaTypes } from '@/test/factories';
import { setPreferences } from '@/test/page';
import { linkStub } from '@/test/stubs';
import { mount, type VueWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

const DUNE = mediaSummary({ type: 'movie', ref: '438631', title: 'Dune', posterPath: '/dune.jpg', year: 2021 });
const global = { stubs: { Link: linkStub, CardBusyOverlay: true, EpisodeProgressBar: true } };

/** Every card the grids and shelves draw, as the pages fill them. */
const CARDS: [string, () => VueWrapper, string][] = [
    ['a title', () => mount(MediaCard, { props: { media: DUNE }, global }), '/movie.details/438631'],
    [
        'a person',
        () =>
            mount(CreatorCard, {
                props: { media: mediaSummary({ type: 'person', ref: '6384', title: 'Keanu Reeves', posterPath: '/k.jpg' }) },
                global,
            }),
        '/person.details/tmdb/6384',
    ],
    [
        'a collection',
        () => mount(CollectionCard, { props: { collection: mediaSummary({ type: 'collection', ref: '726871', title: 'Dune Collection' }) }, global }),
        '/collections.show/tmdb/726871',
    ],
    ['an Up Next entry', () => mount(UpNextCard, { props: { entry: upNextEntry() }, global }), '/season.details/95396/1'],
    [
        'a title in progress',
        () => mount(PlayingCard, { props: { entry: { media: DUNE, progress: null, nextPart: null, remainingShare: null, at: null } }, global }),
        '/movie.details/438631',
    ],
    [
        'a show done',
        () =>
            mount(CompletedShowCard, {
                props: {
                    entry: {
                        show: mediaSummary({ type: 'show', ref: '95396', title: 'Severance' }),
                        watchedEpisodes: 10,
                        airedEpisodes: 10,
                        skippedEpisodes: 0,
                        watchedMinutes: 500,
                        segments: [],
                    },
                },
                global,
            }),
        '/show.details/95396',
    ],
    [
        'a book done',
        () =>
            mount(CompletedPlayingCard, {
                props: { entry: { media: mediaSummary({ type: 'book', ref: 'b1', title: 'Dune', progressTotal: 400 }), amount: 400 } },
                global,
            }),
        '/title.details/book/b1',
    ],
    [
        'a suggestion',
        () =>
            mount(SubjectCard, {
                props: {
                    subject: { key: 'k', title: 'Dune Collection', caption: null, finished: null, total: null, posterPath: null, count: 2 },
                    href: '/suggestions/k',
                },
                global,
            }),
        '/suggestions/k',
    ],
];

describe('cards', () => {
    it.each(CARDS)('%s is one stop for the keyboard: its title, whose link spans the card', (_name, card, href) => {
        const wrapper = card();
        const title = wrapper.get('[data-card-link]');

        expect(wrapper.findAll(`a[href="${href}"]`)).toHaveLength(1);
        expect(title.attributes('href')).toBe(href);
        expect(title.classes()).toContain('after:inset-0');
        // Its cut-short hint stands above the span, where a pointer reaches it.
        expect(title.get('span').classes()).toContain('relative');
        expect(wrapper.find('[data-card]').exists()).toBe(true);
        // The poster, its badges and the card's buttons stand outside the link.
        expect(wrapper.find('a img').exists()).toBe(false);
        expect(wrapper.find('a button').exists()).toBe(false);
    });

    it('lets the show under an Up Next episode lead to the show, above the card link', () => {
        const wrapper = mount(UpNextCard, { props: { entry: upNextEntry() }, global });
        const show = wrapper.findAll('a').filter((link) => link.attributes('data-card-link') === undefined);

        expect(show).toHaveLength(1);
        expect(show[0]?.attributes('href')).toBe('/show.details/95396');
        expect(show[0]?.classes()).toContain('z-10');
    });

    it('keeps the show under an Up Next episode from being a second link when the card itself opens the show', () => {
        setPreferences({ up_next_target: 'show' });
        const wrapper = mount(UpNextCard, { props: { entry: upNextEntry() }, global });

        expect(wrapper.findAll('a')).toHaveLength(1);
        expect(wrapper.get('a').attributes('href')).toBe('/show.details/95396');
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const wrapper = mount(MediaCard, { props: { media: DUNE }, global, attachTo: document.body });

        await expectAccessible(wrapper);
        wrapper.unmount();
    });
});
