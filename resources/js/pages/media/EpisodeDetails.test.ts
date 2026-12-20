import DetailsModal from '@/components/media/DetailsModal.vue';
import NeighbourArrow from '@/components/media/NeighbourArrow.vue';
import SpoilerBlur from '@/components/media/SpoilerBlur.vue';
import EpisodeDetails from '@/pages/media/EpisodeDetails.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { detailValue } from '@/test/details';
import { credit, mediaDetails, useMediaTypes, userState, type MediaDetailsFields } from '@/test/factories';
import { setPageProps, setPreferences } from '@/test/page';
import { appLayoutStub } from '@/test/stubs';
import type { EpisodeExtra } from '@/types/extras';
import type { VideoData } from '@/types/generated';
import type { MediaDetails } from '@/types/media';
import { mount, shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

const PROMO: VideoData = { key: 'promo', site: 'YouTube', type: 'Teaser', name: 'Next on Severance', official: true, publishedAt: null };

function episode(fields: MediaDetailsFields<EpisodeExtra> = {}): MediaDetails<EpisodeExtra> {
    return mediaDetails<EpisodeExtra>({
        type: 'episode',
        ref: '95396:2:1',
        title: 'Hello, Ms. Cobel',
        number: 1,
        releaseDate: '2025-01-17',
        ...fields,
        extra: { showRef: '95396', showTitle: 'Severance', seasonNumber: 2, ...fields.extra },
    });
}

function page(details: MediaDetails<EpisodeExtra> = episode(), airTime: string | null = null) {
    return shallowMount(EpisodeDetails, {
        props: { episode: details, airTime },
        global: { stubs: { AppLayout: appLayoutStub, Link: false, MetaLine: false } },
    });
}

const protectSpoilers = () => setPreferences({ spoiler_protection: true });

describe('where the episode stands', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        setPageProps({ userStates: { 'episode:95396:2:1': userState({ watched: true, plays: 1, rating: 8 }) } });
        const details = episode({
            backdropPath: '/cobel.jpg',
            runtime: 50,
            communityRating: 8.6,
            overview: 'Mark returns to Lumon to find the severed floor changed.',
            cast: [credit({ personRef: '1', name: 'Adam Scott', role: 'Mark Scout', profilePath: '/adam.jpg' })],
            crew: [credit({ personRef: '3', name: 'Ben Stiller', department: 'directing', role: 'Director' })],
            backdrops: ['/cobel.jpg', '/hallway.jpg'],
            videos: [PROMO],
            extra: {
                seasonTitle: 'Season 2',
                prev: { ref: '95396:1:9', seasonNumber: 1, episodeNumber: 9, title: 'The We We Are' },
                next: { ref: '95396:2:2', seasonNumber: 2, episodeNumber: 2, title: 'Goodbye, Mrs. Selvig' },
            },
        });

        const wrapper = mount(EpisodeDetails, {
            props: {
                episode: details,
                airTime: '2025-01-17T02:00:00Z',
                playLink: { url: 'https://app.plex.tv/episode/1', app: 'Plex', wholeShow: false, opensBeside: true },
            },
            global: { stubs: { AppLayout: appLayoutStub } },
        });

        await expectAccessible(wrapper);
    });

    it('leads to the episodes on either side, across the season boundary', () => {
        const arrows = page(
            episode({
                extra: {
                    prev: { ref: '95396:1:9', seasonNumber: 1, episodeNumber: 9, title: 'The We We Are' },
                    next: { ref: '95396:2:2', seasonNumber: 2, episodeNumber: 2, title: 'Goodbye, Mrs. Selvig' },
                },
            }),
        ).findAllComponents(NeighbourArrow);

        expect(arrows.map((arrow) => [arrow.props('href'), arrow.props('code')])).toEqual([
            ['/episode.details/95396/1/9', 'S01E09'],
            ['/episode.details/95396/2/2', 'S02E02'],
        ]);
    });

    it('leads back to its show and its season, named by number when the provider gives the season no title', () => {
        const trail = page().find('nav');

        expect(trail.findAll('a').map((link) => [link.text(), link.attributes('href')])).toEqual([
            ['Severance', '/show.details/95396'],
            ['Season 2', '/season.details/95396/2'],
        ]);
    });
});

describe('when it airs', () => {
    it('adds the broadcast time once it is known', () => {
        expect(page(episode(), '2025-01-17T02:00:00Z').text()).toContain('2:00 AM');
    });

    it("dates a broadcast on the viewer's day of it, the day the calendar shows", () => {
        setPreferences({ timezone: 'Europe/Warsaw' });
        const wrapper = page(episode({ releaseDate: '2025-01-16' }), '2025-01-17T02:00:00Z');

        expect(wrapper.text()).toContain('January 17, 2025');
        expect(wrapper.text()).not.toContain('January 16, 2025');
    });

    it('takes the stored slot until the broadcast time arrives', () => {
        setPreferences({ timezone: 'Europe/Warsaw' });
        const wrapper = page(episode({ releaseDate: '2025-01-16', releaseTime: '2025-01-17T02:00:00Z' }));

        expect(wrapper.text()).toContain('January 17, 2025');
        expect(wrapper.text()).toContain('3:00 AM');
    });

    it('says the air date is unknown rather than leaving a gap', () => {
        expect(page(episode({ releaseDate: null })).text()).toContain('Air date unknown');
    });

    it('lists a theatrical screening among the details only for an episode that had one', () => {
        const screened = (details: MediaDetails<EpisodeExtra>) =>
            detailValue(page(details).findComponent(DetailsModal).props('rows'), 'Screened theatrically');

        expect(screened(episode({ extra: { screenedTheatrically: true } }))).toBe('Yes');
        expect(screened(episode())).toBeNull();
    });
});

describe('the promos', () => {
    it('stay hidden for a viewer who protects spoilers, until the episode is watched', () => {
        protectSpoilers();

        expect(
            page(episode({ videos: [PROMO] }))
                .findComponent(SpoilerBlur)
                .props('active'),
        ).toBe(true);

        setPageProps({ userStates: { 'episode:95396:2:1': userState({ watched: true, plays: 1 }) } });

        expect(
            page(episode({ videos: [PROMO] }))
                .findComponent(SpoilerBlur)
                .props('active'),
        ).toBe(false);
    });

    it('show once the viewer opens them', async () => {
        protectSpoilers();
        const wrapper = page(episode({ videos: [PROMO] }));

        await wrapper.findComponent(SpoilerBlur).vm.$emit('reveal');

        expect(wrapper.findComponent(SpoilerBlur).props('active')).toBe(false);
    });

    it('leave no empty wrapper on an episode without any', () => {
        expect(page().findComponent(SpoilerBlur).exists()).toBe(false);
    });
});
