import CollectionRatingsSection from '@/components/media/CollectionRatingsSection.vue';
import { mediaSummary } from '@/test/factories';
import type { MediaSummary } from '@/types/media';
import { mount, type VueWrapper } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

const part = (
    title: string,
    rating: number | null,
    releaseDate: string | null,
    year: number | null = releaseDate ? Number(releaseDate.slice(0, 4)) : null,
) => mediaSummary({ ref: title, title, communityRating: rating, releaseDate, year });

const section = (parts: MediaSummary[]): VueWrapper => mount(CollectionRatingsSection, { props: { parts } });

const tiles = (grid: VueWrapper) => grid.findAll('button[aria-label]').map((tile) => tile.attributes('aria-label'));

describe('CollectionRatingsSection', () => {
    it('stays away until two parts have a rating', () => {
        expect(
            section([part('Dune', 8.0, '2021-10-22'), part('Dune: Part Three', null, null)])
                .find('section')
                .exists(),
        ).toBe(false);
    });

    it('lines the parts up by release, an unreleased one trailing at the end', () => {
        const grid = section([part('Dune: Part Three', null, null), part('Dune: Part Two', 8.2, '2024-03-01'), part('Dune', 7.8, '2021-10-22')]);

        expect(tiles(grid)).toEqual(['Dune: 7.8', 'Dune: Part Two: 8.2', 'Dune: Part Three']);
        expect(grid.text()).toContain('N/A');
    });

    it('falls back to the year for a part without a release date, and to the title between parts of one year', () => {
        const grid = section([part('Returns', 7.0, null, 1999), part('Begins', 8.0, null, 1999), part('Origins', 6.5, '1980-05-01')]);

        expect(tiles(grid)).toEqual(['Origins: 6.5', 'Begins: 8.0', 'Returns: 7.0']);
    });

    it('averages the parts that have a rating', () => {
        const grid = section([part('Dune', 7.8, '2021-10-22'), part('Dune: Part Two', 8.2, '2024-03-01'), part('Dune: Part Three', null, null)]);

        expect(grid.text()).toMatch(/Avg\s*8\.0/);
    });

    it('names the part, its rating and its release when a tile is focused', async () => {
        const grid = section([part('Dune', 7.8, '2021-10-22'), part('Dune: Part Two', 8.2, '2024-03-01')]);

        await grid.find('button[aria-label="Dune: Part Two: 8.2"]').trigger('focus');

        expect(grid.text()).toContain('March 1, 2024');
    });

    it('draws the trajectory on request, a dot for each rated part', async () => {
        const grid = section([part('Dune', 7.8, '2021-10-22'), part('Dune: Part Two', 8.2, '2024-03-01'), part('Dune: Part Three', null, null)]);

        await grid.find('select').setValue('chart');

        expect(grid.find('svg[role="img"]').exists()).toBe(true);
        expect(grid.findAll('circle')).toHaveLength(2);
    });
});
