import ClampedText from '@/components/ClampedText.vue';
import FactTilesSection from '@/components/media/FactTilesSection.vue';
import MediaTitleHeader from '@/components/media/MediaTitleHeader.vue';
import OverviewSection from '@/components/media/OverviewSection.vue';
import RecommendationsBand from '@/components/media/RecommendationsBand.vue';
import RelatedTitles from '@/components/media/RelatedTitles.vue';
import MangaDetails from '@/pages/media/MangaDetails.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { detailValue, shownLabels } from '@/test/details';
import { mediaDetails, mediaSummary, useMediaTypes } from '@/test/factories';
import { titlePageStubs } from '@/test/stubs';
import type { MangaExtra } from '@/types/extras';
import type { DetailRow, MediaDetails, TitleTie } from '@/types/media';
import { mount, shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

function manga(extra: Partial<MediaDetails<MangaExtra>['extra']> = {}): MediaDetails<MangaExtra> {
    return mediaDetails<MangaExtra>({ type: 'manga', ref: '23390', provider: 'mal', title: 'Attack on Titan', extra });
}

function render(details: MediaDetails<MangaExtra>, relatedTitles: TitleTie[] = []) {
    return shallowMount(MangaDetails, {
        props: { manga: details, relatedTitles },
        global: { stubs: { ...titlePageStubs } },
    });
}

function rows(extra: Partial<MediaDetails<MangaExtra>['extra']>): DetailRow[] {
    return render(manga(extra)).findComponent(MediaTitleHeader).props('detailRows');
}

beforeEach(() => useMediaTypes());

describe('MangaDetails', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const details = mediaDetails<MangaExtra>({
            type: 'manga',
            ref: '23390',
            provider: 'mal',
            title: 'Attack on Titan',
            year: 2009,
            posterPath: '/aot.jpg',
            releaseDate: '2009-09-09',
            status: 'finished',
            communityRating: 8.5,
            overview: 'Humanity lives behind walls that keep out the man-eating Titans.',
            genres: ['Action', 'Drama'],
            rankings: [
                { kind: 'score', position: 1 },
                { kind: 'popularity', position: 12 },
            ],
            related: [mediaSummary({ type: 'manga', ref: '656', provider: 'mal', title: 'Vagabond', posterPath: '/vagabond.jpg' })],
            extra: {
                authors: ['Hajime Isayama'],
                authorRoles: { 'Hajime Isayama': ['story', 'art'] },
                chapters: 141,
                volumes: 34,
                mangaFormat: 'manga',
                magazine: 'Bessatsu Shounen Magazine',
                readersCount: 600000,
                ratingsCount: 300000,
                endDate: '2021-04-09',
                originalTitle: '進撃の巨人',
                alternativeTitles: ['Shingeki no Kyojin'],
                background: 'Won the Kodansha Manga Award.',
            },
        });
        const relatedTitles: TitleTie[] = [
            {
                relation: 'spin_off',
                label: 'Spin-off',
                media: mediaSummary({ type: 'manga', ref: '44001', provider: 'mal', title: 'Before the Fall' }),
            },
        ];
        const otherMedia: TitleTie[] = [
            { relation: 'adaptation', label: null, media: mediaSummary({ type: 'show', ref: '1429', title: 'Attack on Titan', year: 2013 }) },
        ];

        const wrapper = mount(MangaDetails, { props: { manga: details, relatedTitles, otherMedia }, global: { stubs: titlePageStubs } });

        await expectAccessible(wrapper);
    });

    it('opens the details with its status, date, original title and authors', () => {
        const details = mediaDetails<MangaExtra>({
            type: 'manga',
            status: 'finished',
            releaseDate: '2009-09-09',
            extra: { originalTitle: '進撃の巨人', authors: ['Hajime Isayama'], magazine: 'Bessatsu Shounen Magazine' },
        });

        expect(shownLabels(render(details).findComponent(MediaTitleHeader).props('detailRows')).slice(0, 4)).toEqual([
            'Status',
            'Release date',
            'Original title',
            'Authors',
        ]);
    });

    it('names the original title and the other names the manga goes by', () => {
        const detailRows = rows({ originalTitle: '進撃の巨人', alternativeTitles: ['Shingeki no Kyojin', 'AoT'] });

        expect(detailValue(detailRows, 'Original title')).toBe('進撃の巨人');
        expect(detailValue(detailRows, 'Alternative titles')).toBe('Shingeki no Kyojin, AoT');
    });

    it('leaves both rows empty for a manga MAL knows by one name', () => {
        const detailRows = rows({ alternativeTitles: [] });

        expect(detailValue(detailRows, 'Original title')).toBeNull();
        expect(detailValue(detailRows, 'Alternative titles')).toBeNull();
    });

    it('names the years it ran among the details, and its rankings as tiles', () => {
        const details = {
            ...manga({ endDate: '2021-05-01' }),
            releaseDate: '1989-08-25',
            rankings: [
                { kind: 'score' as const, position: 1 },
                { kind: 'popularity' as const, position: 12 },
            ],
        };
        const wrapper = render(details);
        const detailRows: DetailRow[] = wrapper.findComponent(MediaTitleHeader).props('detailRows');

        expect(detailValue(detailRows, 'Published')).toBe('1989–2021');
        expect(wrapper.findComponent(FactTilesSection).props('title')).toBe('Rankings');
        expect(
            wrapper
                .findComponent(FactTilesSection)
                .props('tiles')
                .map((tile: { value: string }) => tile.value),
        ).toEqual(['#1', '#12']);
    });

    it('credits the authors under what they did', () => {
        const details = { ...manga({ authors: ['Tsugumi Ohba'], authorRoles: { 'Tsugumi Ohba': ['story'] } }) };

        expect(render(details).findComponent(OverviewSection).props('people')).toMatchObject([{ name: 'Tsugumi Ohba', roles: ['Story'] }]);
    });

    it("shows MAL's background only when there is one, and the recommended manga under their own heading", () => {
        const vagabond = mediaSummary({ type: 'manga', ref: '656', provider: 'mal', title: 'Vagabond' });
        const withBackground = render({ ...manga({ background: 'Won the Tezuka Osamu Cultural Prize.' }), related: [vagabond] });

        expect(withBackground.findComponent(ClampedText).props('text')).toBe('Won the Tezuka Osamu Cultural Prize.');
        expect(render(manga()).findComponent(ClampedText).exists()).toBe(false);

        const band = withBackground.findComponent(RecommendationsBand);

        expect(band.props('related')).toEqual([vagabond]);
        expect(band.props('relatedTitle')).toBe('Recommended manga');
    });

    it('names no years for a manga still to come', () => {
        const upcoming = render({ ...manga(), status: 'not_yet_published', releaseDate: '2027-01-01' });

        expect(detailValue(upcoming.findComponent(MediaTitleHeader).props('detailRows'), 'Published')).toBeNull();
    });

    it('shows the manga MAL ties to it, without naming a source', () => {
        const gaiden: TitleTie = { relation: 'spin_off', label: 'Spin-off', media: mediaSummary({ type: 'manga', ref: '44001', provider: 'mal' }) };
        const section = render(manga(), [gaiden]).findComponent(RelatedTitles);

        expect(section.props('titles')).toEqual([gaiden]);
        expect(section.props('source')).toBeNull();
    });

    it('writes a start known only to the year as the year', () => {
        const yearOnly = render({ ...manga(), extra: { releasePrecision: 'year' }, releaseDate: '1989-01-01' });

        expect(detailValue(yearOnly.findComponent(MediaTitleHeader).props('detailRows'), 'Release date')).toBe('1989');
    });
});
