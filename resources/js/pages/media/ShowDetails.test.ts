import MediaCard from '@/components/media/MediaCard.vue';
import MediaTitleHeader from '@/components/media/MediaTitleHeader.vue';
import OverviewSection from '@/components/media/OverviewSection.vue';
import ShowDetails from '@/pages/media/ShowDetails.vue';
import { chipLabels, detailValue } from '@/test/details';
import { mediaDetails, mediaSummary, useMediaTypes, type MediaDetailsFields } from '@/test/factories';
import { titlePageStubs } from '@/test/stubs';
import type { ShowExtra } from '@/types/extras';
import type { MediaDetails } from '@/types/media';
import { shallowMount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

let mounted: VueWrapper | null = null;

beforeEach(() => useMediaTypes());

// The seasons chip scrolls to an element found by id, so the page is attached to the document; each test takes its own away.
afterEach(() => {
    mounted?.unmount();
    mounted = null;
});

const show = (fields: MediaDetailsFields<ShowExtra> = {}): MediaDetails<ShowExtra> =>
    mediaDetails<ShowExtra>({ type: 'show', ref: '95396', title: 'Severance', ...fields });

const SEASONS = [
    mediaSummary({ type: 'season', ref: '95396:1', title: 'Season 1', extra: { episodeCount: 9 } }),
    mediaSummary({ type: 'season', ref: '95396:2', title: 'Season 2', extra: { episodeCount: 1 } }),
];

function page(details: MediaDetails<ShowExtra>, totalRuntime: number | null = null): VueWrapper {
    mounted?.unmount();
    mounted = shallowMount(ShowDetails, {
        props: { show: details, watchProviders: null, relatedTitles: [], otherMedia: [], playLink: null, totalRuntime },
        global: { stubs: { ...titlePageStubs, MediaGrid: false } },
        attachTo: document.body,
    });

    return mounted;
}

const header = (details: MediaDetails<ShowExtra>, totalRuntime: number | null = null) => page(details, totalRuntime).findComponent(MediaTitleHeader);
const detail = (label: string, details: MediaDetails<ShowExtra>, totalRuntime: number | null = null) =>
    detailValue(header(details, totalRuntime).props('detailRows'), label);

describe('the header', () => {
    it('counts the seasons the provider names, and lets that chip take the viewer to them', () => {
        const scroll = vi.fn();
        const details = show({ status: 'returning_series', runtime: 50, certification: 'TV-MA', children: SEASONS, extra: { seasonCount: 3 } });
        const chips = header(details).props('chips');
        const seasons = chips.at(-1);
        const section = document.getElementById('seasons');

        expect(chipLabels(chips)).toEqual(['Returning series', '50min', 'TV-MA', '3 seasons']);

        if (typeof seasons !== 'object' || !('onClick' in seasons) || section === null) {
            throw new Error('The seasons chip leads nowhere.');
        }

        section.scrollIntoView = scroll;
        seasons.onClick();

        expect(scroll).toHaveBeenCalled();
    });

    it('counts the seasons it holds when the provider names none, and offers no jump without any', () => {
        expect(header(show()).props('chips')).toEqual(['0 seasons']);
        expect(detail('Seasons', show({ children: SEASONS }))).toBe('2');
    });

    it('names the episodes that also played in cinemas by their codes', () => {
        const screened = [
            { seasonNumber: 2, episodeNumber: 5 },
            { seasonNumber: 4, episodeNumber: 1 },
        ];

        expect(detail('Screened theatrically', show({ extra: { screenedTheatrically: screened } }))).toBe('S02E05, S04E01');
        expect(detail('Screened theatrically', show())).toBeNull();
    });

    it('adds the whole series watch time once it has been summed', () => {
        expect(detail('Total runtime', show(), 3000)).toBe('2d 2h');
        expect(detail('Total runtime', show())).toBeNull();
    });
});

describe('the page body', () => {
    it("names the show's creators under the overview, as creators", () => {
        const people = page(show({ extra: { createdBy: [{ name: 'Dan Erickson', kind: 'person', ref: '1', provider: 'tmdb', logoPath: null }] } }))
            .findComponent(OverviewSection)
            .props('people');

        expect((people ?? []).map(({ name, roles }) => [name, roles])).toEqual([['Dan Erickson', ['Creator']]]);
    });

    it('lists each season with how many episodes it has', () => {
        const cards = page(show({ children: SEASONS })).findAllComponents(MediaCard);

        expect(cards.map((card) => card.props('subtitle'))).toEqual(['9 episodes', '1 episode']);
    });
});
