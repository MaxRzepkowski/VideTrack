import EpisodeRatingsSection from '@/components/media/EpisodeRatingsSection.vue';
import { buttonNamed } from '@/test/dom';
import { setPageProps } from '@/test/page';
import type { EpisodeRating, SeasonRatings } from '@/types/media';
import { mount, type VueWrapper } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

const episode = (number: number, rating: number | null, title = `Episode ${number}`): EpisodeRating => ({
    episode: number,
    title,
    rating,
    airDate: '2022-02-18',
});

const season = (number: number, ratings: (number | null)[], first = 1): SeasonRatings => ({
    season: number,
    episodes: ratings.map((rating, index) => episode(first + index, rating)),
});

const section = (seasons: SeasonRatings[]): VueWrapper => mount(EpisodeRatingsSection, { props: { seasons } });

/** What each cell of the grid says to a screen reader, row by row. */
const cells = (grid: VueWrapper) => grid.findAll('button[aria-label]').map((cell) => cell.attributes('aria-label'));

describe('EpisodeRatingsSection', () => {
    it('stays away with fewer than two ratings, and leaves out a season nobody rated', () => {
        expect(
            section([season(1, [8.1])])
                .find('section')
                .exists(),
        ).toBe(false);

        const grid = section([season(1, [8.1, 8.4]), season(2, [null, null])]);

        expect(grid.text()).toContain('S1');
        expect(grid.text()).not.toContain('S2');
    });

    it('lays the seasons out as columns, an episode per row, the rating to one decimal', () => {
        const grid = section([season(1, [8.1, 8.4, 9.0]), season(2, [7.6, null])]);

        // Row by row: E1 of each season, then E2, then E3, which the second season does not have.
        expect(cells(grid)).toEqual(['Episode 1: 8.1', 'Episode 1: 7.6', 'Episode 2: 8.4', 'Episode 2', 'Episode 3: 9.0']);
        expect(grid.text()).toContain('E3');
    });

    it('writes the ratings as the reader’s language does', () => {
        setPageProps({ locale: 'pl', languageTag: 'pl-PL' });

        expect(cells(section([season(1, [8.1, 9])]))).toEqual(['Episode 1: 8,1', 'Episode 2: 9,0']);
    });

    it('marks an episode nobody rated apart from one that does not exist', () => {
        const grid = section([season(1, [8.1, null]), season(2, [7.6, 7.9, 8.0])]);

        // The first season has no third episode: its slot in that row is not a cell at all.
        expect(cells(grid)).toEqual(['Episode 1: 8.1', 'Episode 1: 7.6', 'Episode 2', 'Episode 2: 7.9', 'Episode 3: 8.0']);
        expect(grid.find('button[aria-label="Episode 2"]').text()).toBe('–');
    });

    it("averages each season's rated episodes under its column", () => {
        const grid = section([season(1, [8.0, 9.0, null]), season(2, [7.0, 7.5])]);

        expect(grid.text()).toContain('Avg');
        expect(grid.text()).toMatch(/8\.5.*7\.3/);
    });

    it('drops the episode labels for a show numbered across seasons, where E1 would be a lie', () => {
        const grid = section([season(1, [8.0, 8.2]), season(2, [8.4, 8.6], 62)]);

        expect(grid.text()).not.toContain('E1');
        expect(grid.text()).not.toContain('Avg');
        expect(cells(grid)).toContain('Episode 62: 8.4');
    });

    it('folds a long season to its first rows, and shows the rest on request', async () => {
        const grid = section([
            season(
                1,
                Array.from({ length: 15 }, () => 8),
            ),
        ]);

        const folded = cells(grid).length;

        expect(folded).toBeGreaterThan(0);
        expect(folded).toBeLessThan(15);

        await buttonNamed(grid, `Show ${15 - folded} more`).trigger('click');

        expect(cells(grid)).toHaveLength(15);
    });

    it('names the episode, its code and its air date when a cell is focused', async () => {
        const grid = section([season(2, [8.1, 9.3])]);

        await grid.find('button[aria-label="Episode 2: 9.3"]').trigger('focus');

        expect(grid.text()).toContain('S02E02');
        expect(grid.text()).toContain('February 18, 2022');
    });

    it('draws the trajectory as a chart on request, each season with its average', async () => {
        const grid = section([season(1, [8.0, 9.0]), season(2, [7.0, 7.5])]);

        await grid.find('select').setValue('chart');

        expect(grid.find('svg[role="img"]').exists()).toBe(true);
        expect(grid.findAll('circle')).toHaveLength(4);
        expect(grid.find('svg').text()).toMatch(/S1\s*8\.5.*S2\s*7\.3/);
    });
});
