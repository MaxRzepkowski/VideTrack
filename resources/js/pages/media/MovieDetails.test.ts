import CollectionBanner from '@/components/media/CollectionBanner.vue';
import MediaTitleHeader from '@/components/media/MediaTitleHeader.vue';
import OverviewSection from '@/components/media/OverviewSection.vue';
import MovieDetails from '@/pages/media/MovieDetails.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { detailValue, shownLabels } from '@/test/details';
import { credit, mediaDetails, mediaSummary, useMediaTypes, video, type MediaDetailsFields } from '@/test/factories';
import { setPageProps } from '@/test/page';
import { titlePageStubs } from '@/test/stubs';
import type { MovieExtra } from '@/types/extras';
import type { CollectionBannerData, MediaDetails, TitleTie, WatchAvailability } from '@/types/media';
import { mount, shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

const VILLENEUVE = credit({ personRef: '137427', name: 'Denis Villeneuve', department: 'directing', role: 'Director' });
const SPAIHTS = credit({ personRef: '1', name: 'Jon Spaihts', department: 'writing', role: 'Screenplay' });
const HERBERT = credit({ personRef: '2', name: 'Frank Herbert', department: 'writing', role: 'Novel' });

const movie = (fields: MediaDetailsFields<MovieExtra> = {}): MediaDetails<MovieExtra> =>
    mediaDetails<MovieExtra>({ type: 'movie', ref: '438631', title: 'Dune', ...fields });

function page(details: MediaDetails<MovieExtra>, collection: CollectionBannerData | null = null) {
    return shallowMount(MovieDetails, {
        props: { movie: details, collection, watchProviders: null, relatedTitles: [], otherMedia: [], playLink: null },
        global: { stubs: titlePageStubs },
    });
}

const row = (details: MediaDetails<MovieExtra>, label: string) =>
    detailValue(page(details).findComponent(MediaTitleHeader).props('detailRows'), label);

describe('MovieDetails', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const details = movie({
            year: 2021,
            posterPath: '/dune.jpg',
            backdropPath: '/arrakis.jpg',
            releaseDate: '2021-10-22',
            status: 'released',
            runtime: 155,
            certification: 'PG-13',
            communityRating: 7.8,
            tagline: 'Beyond fear, destiny awaits.',
            overview: 'Paul Atreides leads nomadic tribes in a battle to control the desert planet Arrakis.',
            genres: ['Science Fiction', 'Adventure'],
            originalLanguage: 'en',
            cast: [
                credit({ personRef: '1190668', name: 'Timothée Chalamet', role: 'Paul Atreides', profilePath: '/timothee.jpg' }),
                credit({ personRef: '505710', name: 'Zendaya', role: 'Chani', order: 1 }),
            ],
            crew: [VILLENEUVE, SPAIHTS, HERBERT],
            releases: [
                { region: 'US', kind: 'theatrical', date: '2021-10-22', note: null },
                { region: 'US', kind: 'digital', date: '2021-10-22', note: 'HBO Max' },
                { region: 'PL', kind: 'theatrical', date: '2021-10-22', note: null },
            ],
            videos: [video({ name: 'Official Trailer' }), video({ key: 'teaser', type: 'Teaser', name: 'Teaser' })],
            backdrops: ['/arrakis.jpg', '/sandworm.jpg'],
            posters: ['/dune.jpg'],
            logos: ['/dune-logo.png'],
            related: [mediaSummary({ ref: '693134', title: 'Dune: Part Two', year: 2024, posterPath: '/dune2.jpg' })],
            similar: [mediaSummary({ ref: '335984', title: 'Blade Runner 2049', year: 2017 })],
            extra: {
                budget: 165000000,
                revenue: 402000000,
                productionCountries: ['US', 'CA'],
                spokenLanguages: ['English'],
                logoPath: '/dune-logo.png',
            },
        });
        const saga: CollectionBannerData = {
            provider: 'tmdb',
            ref: '726871',
            name: 'Dune Collection',
            backdropPath: '/saga.jpg',
            partCount: 2,
            partType: 'movie',
        };
        const watchProviders: WatchAvailability = {
            region: 'US',
            link: 'https://www.themoviedb.org/movie/438631/watch',
            stream: [{ name: 'Max', logoPath: '/max.jpg' }],
            free: [],
            rent: [{ name: 'Apple TV', logoPath: '/apple.jpg' }],
            buy: [{ name: 'Apple TV', logoPath: '/apple.jpg' }],
        };
        const relatedTitles: TitleTie[] = [
            { relation: 'next', label: null, media: mediaSummary({ ref: '693134', title: 'Dune: Part Two', year: 2024 }) },
        ];
        const otherMedia: TitleTie[] = [
            {
                relation: 'based_on',
                label: null,
                media: mediaSummary({ type: 'book', ref: '312460', provider: 'hardcover', title: 'Dune', year: 1965 }),
            },
        ];

        const wrapper = mount(MovieDetails, {
            props: {
                movie: details,
                collection: saga,
                watchProviders,
                offerRegions: ['US', 'PL'],
                relatedTitles,
                otherMedia,
                recentlyViewed: [mediaSummary({ ref: '27205', title: 'Inception', year: 2010 })],
                playLink: { url: 'https://app.plex.tv/movie/1', app: 'Plex', wholeShow: false, opensBeside: true },
            },
            global: { stubs: titlePageStubs },
        });

        await expectAccessible(wrapper);
    });

    it('chips the runtime and the certification it has', () => {
        expect(
            page(movie({ runtime: 155, certification: 'PG-13' }))
                .findComponent(MediaTitleHeader)
                .props('chips'),
        ).toEqual(['2h 35min', { label: 'PG-13', certification: true }]);
        expect(page(movie()).findComponent(MediaTitleHeader).props('chips')).toEqual([]);
    });

    it('opens the details with its status, date, original title and makers', () => {
        const details = movie({
            status: 'released',
            releaseDate: '2021-09-15',
            originalLanguage: 'en',
            crew: [VILLENEUVE, SPAIHTS],
            extra: { originalTitle: 'Dune: Part One', budget: 165_000_000 },
        });

        expect(shownLabels(page(details).findComponent(MediaTitleHeader).props('detailRows')).slice(0, 6)).toEqual([
            'Status',
            'Release date',
            'Original title',
            'Director',
            'Writers',
            'Original language',
        ]);
    });

    it('names its languages in the reader’s language', () => {
        setPageProps({ locale: 'pl', languageTag: 'pl-PL' });
        const details = movie({ originalLanguage: 'de', extra: { spokenLanguages: ['German', 'French'], spokenLanguageCodes: ['de', 'fr'] } });

        expect(row(details, 'Original language')).toBe('niemiecki');
        expect(row(details, 'Languages')).toBe('niemiecki, francuski');
    });

    it('names who directed it and who wrote the screenplay, leaving out the author of the source', () => {
        const details = movie({ crew: [VILLENEUVE, SPAIHTS, HERBERT] });

        expect(row(details, 'Director')).toBe('Denis Villeneuve');
        expect(row(details, 'Writers')).toBe('Jon Spaihts');
    });

    it('puts the key crew under the overview with their jobs', () => {
        const people = page(movie({ crew: [VILLENEUVE, SPAIHTS] }))
            .findComponent(OverviewSection)
            .props('people');

        expect((people ?? []).map(({ name, roles }) => [name, roles])).toEqual([
            ['Denis Villeneuve', ['Director']],
            ['Jon Spaihts', ['Screenplay']],
        ]);
    });

    it('spells out the money and the countries it was made in, and leaves out what is unknown', () => {
        const details = movie({ extra: { budget: 165000000, revenue: null, productionCountries: ['US', 'CA'] } });

        expect(row(details, 'Budget')).toBe('$165,000,000');
        expect(row(details, 'Revenue')).toBeNull();
        expect(row(details, 'Production countries')).toBe('United States, Canada');
    });

    it('shows the banner of the collection the film belongs to, and none without one', () => {
        const saga: CollectionBannerData = {
            provider: 'tmdb',
            ref: '726871',
            name: 'Dune Collection',
            backdropPath: null,
            partCount: 2,
            partType: 'movie',
        };

        expect(page(movie(), saga).findComponent(CollectionBanner).props('collection')).toEqual(saga);
        expect(page(movie()).findComponent(CollectionBanner).exists()).toBe(false);
    });
});
