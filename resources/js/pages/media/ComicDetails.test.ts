import MediaTitleHeader from '@/components/media/MediaTitleHeader.vue';
import OverviewSection from '@/components/media/OverviewSection.vue';
import ComicDetails from '@/pages/media/ComicDetails.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { mediaDetails, mediaSummary, useMediaTypes, type MediaDetailsFields } from '@/test/factories';
import { titlePageStubs } from '@/test/stubs';
import type { ComicExtra } from '@/types/extras';
import type { MediaDetails } from '@/types/media';
import { mount, shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

const comic = (fields: MediaDetailsFields<ComicExtra> = {}): MediaDetails<ComicExtra> =>
    mediaDetails<ComicExtra>({ type: 'comic', ref: '4050-18166', provider: 'comicvine', title: 'Saga', year: 2012, ...fields });

function page(details: MediaDetails<ComicExtra>) {
    return shallowMount(ComicDetails, {
        props: { comic: details },
        global: { stubs: titlePageStubs },
    });
}

describe('ComicDetails', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const details = comic({
            posterPath: '/saga.jpg',
            releaseDate: '2012-03-14',
            overview: 'Two soldiers from opposite sides of a galactic war fall in love.',
            genres: ['Science fiction'],
            extra: { publisher: 'Image', issues: 66, creators: ['Brian K. Vaughan', 'Fiona Staples'] },
        });
        const otherMedia = [
            { relation: 'adaptation' as const, label: null, media: mediaSummary({ type: 'show', ref: '1', title: 'Saga', year: 2027 }) },
        ];
        const recentlyViewed = [mediaSummary({ type: 'comic', ref: '4050-1', provider: 'comicvine', title: 'Paper Girls', year: 2015 })];

        const wrapper = mount(ComicDetails, { props: { comic: details, otherMedia, recentlyViewed }, global: { stubs: titlePageStubs } });

        await expectAccessible(wrapper);
    });

    it('chips the publisher and how many issues the volume runs to', () => {
        const chips = page(comic({ extra: { publisher: 'Image', issues: 66 } }))
            .findComponent(MediaTitleHeader)
            .props('chips');

        expect(chips).toEqual(['Image', '66 issues']);
    });

    it('chips nothing the provider did not say', () => {
        expect(page(comic()).findComponent(MediaTitleHeader).props('chips')).toEqual([]);
    });

    it('names its creators under the overview and among the details, with the year of the first issue', () => {
        const wrapper = page(comic({ extra: { creators: ['Brian K. Vaughan', 'Fiona Staples'] } }));
        const people = wrapper.findComponent(OverviewSection).props('people') ?? [];
        const rows = wrapper.findComponent(MediaTitleHeader).props('detailRows');

        expect(people.map(({ name, roles }) => [name, roles])).toEqual([
            ['Brian K. Vaughan', ['Creator']],
            ['Fiona Staples', ['Creator']],
        ]);
        expect(rows.map((row) => [row.label, row.value])).toEqual([
            ['Publisher', null],
            ['Creators', 'Brian K. Vaughan, Fiona Staples'],
            ['First issue year', '2012'],
            ['Issues', null],
        ]);
    });
});
