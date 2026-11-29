import Discover from '@/pages/media/Discover.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { mediaSummary, useMediaTypes } from '@/test/factories';
import { appLayoutStub } from '@/test/stubs';
import type { MediaSummary } from '@/types/media';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, it } from 'vitest';

beforeEach(() => useMediaTypes());

const book = (ref: string, title: string, fields: Partial<MediaSummary> = {}): MediaSummary =>
    mediaSummary({ type: 'book', ref, provider: 'hardcover', title, ...fields });

/** The page as the server sends it for a type browsed by sections and genres, nothing filtered and nothing failed. */
const browsing = {
    type: 'book',
    availableTypes: ['show', 'movie', 'book', 'person'],
    trending: [book('1', 'The Hobbit', { posterPath: '/hobbit.jpg', year: 1937, communityRating: 8.6 }), book('2', 'Dune', { year: 1965 })],
    popular: [book('3', 'Earthsea', { year: 1968 })],
    upcoming: [book('4', 'The Winds of Winter', { releaseDate: '2027-03-01' })],
    genres: [
        { ref: 'fantasy', name: 'Fantasy' },
        { ref: 'horror', name: 'Horror' },
    ],
    genre: null,
    genreName: null,
    genreItems: [],
    genrePagination: null,
    filters: null,
    activeFilters: {},
    filterCount: null,
    filteredItems: [],
    filteredPagination: null,
    people: [],
    peoplePagination: null,
    failed: false,
};

describe('Discover', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const people = [
            mediaSummary({
                type: 'person',
                ref: '6384',
                title: 'Keanu Reeves',
                posterPath: '/keanu.jpg',
                year: null,
                extra: { knownForDepartment: 'acting', knownFor: ['The Matrix'] },
            }),
            mediaSummary({ type: 'person', ref: '1245', title: 'Scarlett Johansson', year: null, extra: { knownForDepartment: 'acting' } }),
        ];
        const stubs = { AppLayout: appLayoutStub };

        await expectAccessible(mount(Discover, { props: browsing, global: { stubs } }));
        await expectAccessible(
            mount(Discover, {
                props: {
                    ...browsing,
                    genre: 'fantasy',
                    genreName: 'Fantasy',
                    genreItems: browsing.trending,
                    genrePagination: { currentPage: 1, totalPages: 4, total: 80 },
                },
                global: { stubs },
            }),
        );
        await expectAccessible(
            mount(Discover, {
                props: { ...browsing, type: 'person', people, peoplePagination: { currentPage: 1, totalPages: 3, total: 60 } },
                global: { stubs },
            }),
        );
    });
});
