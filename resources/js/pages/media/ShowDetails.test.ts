import MediaCard from '@/components/media/MediaCard.vue';
import MediaTitleHeader from '@/components/media/MediaTitleHeader.vue';
import OverviewSection from '@/components/media/OverviewSection.vue';
import ShowDetails from '@/pages/media/ShowDetails.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { chipLabels, detailValue, shownLabels } from '@/test/details';
import { credit, mediaDetails, mediaSummary, useMediaTypes, video, type MediaDetailsFields } from '@/test/factories';
import { setPageProps } from '@/test/page';
import { titlePageStubs } from '@/test/stubs';
import type { ShowExtra } from '@/types/extras';
import type { MediaDetails } from '@/types/media';
import { mount, shallowMount, type VueWrapper } from '@vue/test-utils';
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
    it('opens the details with its status, date, original title and creators', () => {
        const details = show({
            status: 'returning_series',
            releaseDate: '2022-02-17',
            originalLanguage: 'en',
            extra: { originalTitle: 'Severance', createdBy: [{ kind: 'person', provider: 'tmdb', ref: '1', name: 'Dan Erickson', logoPath: null }] },
        });

        expect(shownLabels(header(details).props('detailRows')).slice(0, 5)).toEqual([
            'Status',
            'First air date',
            'Original title',
            'Created by',
            'Original language',
        ]);
    });

    it('names its languages in the reader’s language', () => {
        setPageProps({ locale: 'pl', languageTag: 'pl-PL' });
        const details = show({ originalLanguage: 'de', extra: { spokenLanguages: ['German'], spokenLanguageCodes: ['de'] } });

        expect(detail('Original language', details)).toBe('niemiecki');
        expect(detail('Languages', details)).toBe('niemiecki');
    });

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
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const episode = (number: number, releaseDate: string) =>
            mediaSummary({
                type: 'episode',
                ref: `95396:2:${number}`,
                title: `Episode ${number}`,
                number,
                releaseDate,
                backdropPath: '/still.jpg',
                extra: { seasonNumber: 2 },
            });
        const details = show({
            year: 2022,
            posterPath: '/severance.jpg',
            backdropPath: '/lumon.jpg',
            releaseDate: '2022-02-18',
            status: 'returning_series',
            runtime: 50,
            certification: 'TV-MA',
            communityRating: 8.4,
            overview: 'Mark leads a team of office workers whose memories have been surgically divided.',
            genres: ['Drama', 'Mystery'],
            cast: [
                credit({ personRef: '1', name: 'Adam Scott', role: 'Mark Scout', profilePath: '/adam.jpg', episodeCount: 19 }),
                credit({ personRef: '2', name: 'Britt Lower', role: 'Helly R.', order: 1 }),
            ],
            crew: [credit({ personRef: '3', name: 'Ben Stiller', department: 'directing', role: 'Director' })],
            children: SEASONS,
            videos: [video({ name: 'Season 2 Trailer' })],
            backdrops: ['/lumon.jpg', '/hallway.jpg'],
            posters: ['/severance.jpg'],
            related: [mediaSummary({ type: 'show', ref: '1', title: 'Andor', year: 2022 })],
            similar: [mediaSummary({ type: 'show', ref: '2', title: 'Silo', year: 2023 })],
            extra: {
                seasonCount: 2,
                episodeCount: 19,
                createdBy: [{ name: 'Dan Erickson', kind: 'person', ref: '4', provider: 'tmdb', logoPath: null }],
                networks: [{ name: 'Apple TV+', kind: 'network', ref: '2552', provider: 'tmdb', logoPath: '/apple.png' }],
                lastEpisodeToAir: episode(4, '2026-10-03'),
                nextEpisodeToAir: episode(5, '2026-10-17'),
            },
        });
        const episodeRatings = [
            {
                season: 1,
                episodes: [
                    { episode: 1, title: 'Good News About Hell', rating: 8.1, airDate: '2022-02-18' },
                    { episode: 2, title: 'Half Loop', rating: 8.0, airDate: '2022-02-18' },
                ],
            },
            { season: 2, episodes: [{ episode: 1, title: 'Hello, Ms. Cobel', rating: 8.6, airDate: '2025-01-17' }] },
        ];

        mounted = mount(ShowDetails, {
            props: {
                show: details,
                watchProviders: { region: 'US', link: null, stream: [{ name: 'Apple TV+', logoPath: '/apple.png' }], free: [], rent: [], buy: [] },
                totalRuntime: 950,
                episodeRatings,
                relatedTitles: [
                    { relation: 'spin_off', label: null, media: mediaSummary({ type: 'show', ref: '7', title: 'Lumon Stories', year: 2027 }) },
                ],
                otherMedia: [],
                episodeTimes: { '95396:2:5': '2026-10-17T01:00:00Z' },
                recentlyViewed: [mediaSummary({ type: 'show', ref: '8', title: 'Dark', year: 2017 })],
                playLink: { url: 'https://app.plex.tv/show/1', app: 'Plex', wholeShow: true, opensBeside: true },
            },
            // The ratings arrive as a deferred prop: drawn as they are once it landed.
            global: { stubs: { ...titlePageStubs, Deferred: { template: '<div><slot /></div>' } } },
            attachTo: document.body,
        });

        await expectAccessible(mounted);
    });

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
