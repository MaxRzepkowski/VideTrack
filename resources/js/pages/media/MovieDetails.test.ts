import CollectionBanner from '@/components/media/CollectionBanner.vue';
import MediaTitleHeader from '@/components/media/MediaTitleHeader.vue';
import OverviewSection from '@/components/media/OverviewSection.vue';
import MovieDetails from '@/pages/media/MovieDetails.vue';
import { detailValue } from '@/test/details';
import { credit, mediaDetails, useMediaTypes, type MediaDetailsFields } from '@/test/factories';
import { titlePageStubs } from '@/test/stubs';
import type { MovieExtra } from '@/types/extras';
import type { CollectionBannerData, MediaDetails } from '@/types/media';
import { shallowMount } from '@vue/test-utils';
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
    it('chips the runtime and the certification it has', () => {
        expect(
            page(movie({ runtime: 155, certification: 'PG-13' }))
                .findComponent(MediaTitleHeader)
                .props('chips'),
        ).toEqual(['2h 35min', { label: 'PG-13', certification: true }]);
        expect(page(movie()).findComponent(MediaTitleHeader).props('chips')).toEqual([]);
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
