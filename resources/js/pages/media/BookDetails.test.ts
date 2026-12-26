import CollectionBanner from '@/components/media/CollectionBanner.vue';
import LibraryFallbackNotice from '@/components/media/LibraryFallbackNotice.vue';
import MediaTitleHeader from '@/components/media/MediaTitleHeader.vue';
import OverviewSection from '@/components/media/OverviewSection.vue';
import RecommendationsBand from '@/components/media/RecommendationsBand.vue';
import BookDetails from '@/pages/media/BookDetails.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { shownLabels } from '@/test/details';
import { credit, mediaDetails, mediaSummary, useMediaTypes } from '@/test/factories';
import { titlePageStubs } from '@/test/stubs';
import type { BookExtra } from '@/types/extras';
import type { CreditData } from '@/types/generated';
import type { CollectionBannerData, MediaDetails, MediaSummary, TitleTie } from '@/types/media';
import { mount, shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

function book(extra: Partial<MediaDetails<BookExtra>['extra']> = {}, crew: CreditData[] = []): MediaDetails<BookExtra> {
    return mediaDetails<BookExtra>({ type: 'book', ref: '2459845', provider: 'hardcover', title: 'The Hobbit', crew, extra });
}

function render(props: {
    book: MediaDetails<BookExtra>;
    fromLibrary?: boolean;
    removedAtSource?: boolean;
    collection?: CollectionBannerData | null;
    similar?: MediaSummary[];
}) {
    return shallowMount(BookDetails, {
        props,
        global: { stubs: { ...titlePageStubs, LibraryFallbackNotice: false } },
    });
}

beforeEach(() => useMediaTypes());

describe('BookDetails', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const details = mediaDetails<BookExtra>({
            type: 'book',
            ref: '2459845',
            provider: 'hardcover',
            title: 'The Hobbit',
            year: 1937,
            posterPath: '/hobbit.jpg',
            releaseDate: '1937-09-21',
            communityRating: 8.6,
            overview: 'Bilbo Baggins is swept into a quest for a dragon-guarded treasure.',
            genres: ['Fantasy', 'Adventure'],
            crew: [credit({ personRef: '205738', provider: 'hardcover', name: 'Alan Lee', department: 'art', role: 'illustrator' })],
            extra: {
                authors: ['J.R.R. Tolkien'],
                authorLinks: [{ name: 'J.R.R. Tolkien', kind: 'person', ref: '132049', provider: 'hardcover', logoPath: null }],
                pages: 320,
                series: { name: 'Middle Earth', position: 1 },
                isbn: '9780618260300',
                nonfiction: false,
                readersCount: 52000,
                ratingsCount: 31000,
                contentWarnings: ['Violence'],
                coverColor: '#3a5f2c',
            },
        });
        const collection: CollectionBannerData = {
            provider: 'hardcover',
            ref: '127396',
            name: 'Middle Earth',
            backdropPath: null,
            partCount: 4,
            partType: 'book',
        };
        const similar = [
            mediaSummary({ type: 'book', ref: '312460', provider: 'hardcover', title: 'Dune', posterPath: '/dune.jpg', year: 1965 }),
            mediaSummary({ type: 'book', ref: '312461', provider: 'hardcover', title: 'Earthsea', year: 1968 }),
        ];
        const otherMedia: TitleTie[] = [
            { relation: 'adaptation', label: null, media: mediaSummary({ ref: '49051', title: 'The Hobbit: An Unexpected Journey', year: 2012 }) },
        ];
        const recentlyViewed = [mediaSummary({ type: 'book', ref: '9', provider: 'hardcover', title: 'The Silmarillion', year: 1977 })];

        const wrapper = mount(BookDetails, {
            props: { book: details, collection, similar, otherMedia, recentlyViewed },
            global: { stubs: titlePageStubs },
        });

        await expectAccessible(wrapper);
    });

    it('chips the series position without a trailing .0, and the page count', () => {
        const wrapper = render({ book: book({ series: { name: 'Middle Earth', position: 1.0 }, pages: 320 }) });

        expect(wrapper.findComponent(MediaTitleHeader).props('chips')).toEqual(['Middle Earth #1', '320 pages']);
    });

    it('keeps a fractional series position', () => {
        const wrapper = render({ book: book({ series: { name: 'Middle Earth', position: 2.5 } }) });

        expect(wrapper.findComponent(MediaTitleHeader).props('chips')).toEqual(['Middle Earth #2.5']);
    });

    it('shows the banner of the series the book has a place in, and none without one', () => {
        const collection: CollectionBannerData = {
            provider: 'hardcover',
            ref: '127396',
            name: 'Middle Earth',
            backdropPath: null,
            partCount: 4,
            partType: 'book',
        };

        expect(render({ book: book() }).findComponent(CollectionBanner).exists()).toBe(false);
        expect(render({ book: book(), collection }).findComponent(CollectionBanner).props('collection')).toEqual(collection);
    });

    it('says when the page is served from the library', () => {
        expect(render({ book: book() }).findComponent(LibraryFallbackNotice).exists()).toBe(false);

        const wrapper = render({ book: book(), fromLibrary: true });

        expect(wrapper.text()).toContain('The data provider is unavailable');
    });

    it('shows the similar books once they arrive, under their own heading', () => {
        const dune = mediaSummary({ type: 'book', ref: '312460', provider: 'hardcover', title: 'Dune' });

        expect(render({ book: book() }).findComponent(RecommendationsBand).props('similar')).toEqual([]);

        const band = render({ book: book(), similar: [dune] }).findComponent(RecommendationsBand);

        expect(band.props('similar')).toEqual([dune]);
        expect(band.props('similarTitle')).toBe('Similar books');
    });

    it('chips the kind of a book that is not a plain book', () => {
        const wrapper = render({ book: book({ bookKind: 'graphic_novel', pages: 200 }) });

        expect(wrapper.findComponent(MediaTitleHeader).props('chips')).toEqual(['Graphic novel', '200 pages']);
    });

    it('credits the translator and illustrator in their parts after the authors', () => {
        const illustrator = [credit({ personRef: '205738', provider: 'hardcover', name: 'Alan Lee', department: 'art', role: 'illustrator' })];
        const details = book(
            { authorLinks: [{ name: 'J.R.R. Tolkien', kind: 'person', ref: '132049', provider: 'hardcover', logoPath: null }] },
            illustrator,
        );

        expect(render({ book: details }).findComponent(OverviewSection).props('people')).toEqual([
            { name: 'J.R.R. Tolkien', kind: 'person', ref: '132049', provider: 'hardcover', logoPath: null, roles: ['Author'] },
            { name: 'Alan Lee', ref: '205738', provider: 'hardcover', kind: 'person', roles: ['Illustrator'] },
        ]);
    });

    it('opens the details with its date, original title and authors', () => {
        const details = {
            ...book({ originalTitle: 'The Hobbit, or There and Back Again', authors: ['J.R.R. Tolkien'], pages: 310 }),
            releaseDate: '1937-09-21',
        };
        const rows = render({ book: details }).findComponent(MediaTitleHeader).props('detailRows');

        expect(shownLabels(rows).slice(0, 3)).toEqual(['Release date', 'Original title', 'Authors']);
    });

    it('lists the ISBN and whether it is fiction among the details', () => {
        const rows = render({ book: book({ isbn: '9780618260300', nonfiction: false }) })
            .findComponent(MediaTitleHeader)
            .props('detailRows');

        expect(rows).toContainEqual({ label: 'ISBN', value: '9780618260300' });
        expect(rows).toContainEqual({ label: 'Type', value: 'Fiction' });
    });

    it("names the reader's edition and the original title, and neither for a book in its own language", () => {
        const rows = (extra: Record<string, unknown>) =>
            render({ book: book(extra) })
                .findComponent(MediaTitleHeader)
                .props('detailRows');
        const polish = rows({ originalTitle: 'The Hobbit, or There and Back Again', localEdition: { publisher: 'Iskry', year: 2012 } });

        expect(polish).toContainEqual({ label: 'Original title', value: 'The Hobbit, or There and Back Again' });
        expect(polish).toContainEqual({ label: 'Edition in your language', value: 'Iskry, 2012' });
        expect(rows({ localEdition: { publisher: null, year: 2012 } })).toContainEqual({ label: 'Edition in your language', value: '2012' });
        expect(rows({})).toContainEqual({ label: 'Edition in your language', value: null });
    });

    it('says when the source no longer has the title', () => {
        const wrapper = render({ book: book(), fromLibrary: true, removedAtSource: true });

        expect(wrapper.findComponent(LibraryFallbackNotice).props('removed')).toBe(true);
    });
});
