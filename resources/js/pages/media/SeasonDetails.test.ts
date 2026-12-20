import DetailsModal from '@/components/media/DetailsModal.vue';
import EpisodeOverview from '@/components/media/EpisodeOverview.vue';
import NeighbourArrow from '@/components/media/NeighbourArrow.vue';
import SpoilerBlur from '@/components/media/SpoilerBlur.vue';
import UserRatingBadge from '@/components/media/UserRatingBadge.vue';
import SeasonDetails from '@/pages/media/SeasonDetails.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { credit, mediaDetails, mediaSummary, useMediaTypes, userState, type MediaDetailsFields } from '@/test/factories';
import { nth } from '@/test/lists';
import { setPageProps, setPreferences } from '@/test/page';
import { titlePageStubs } from '@/test/stubs';
import type { SeasonExtra } from '@/types/extras';
import type { MediaDetails, MediaSummary } from '@/types/media';
import { mount, shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

const episode = (number: number, fields: Partial<MediaSummary> = {}): MediaSummary =>
    mediaSummary({ type: 'episode', ref: `95396:1:${number}`, title: `Episode ${number}`, number, ...fields });

const GOOD_NEWS = episode(1, { releaseDate: '2022-02-18', backdropPath: '/good-news.jpg', extra: { runtime: 57, overview: 'Mark is promoted.' } });
const HALF_LOOP = episode(2, { releaseDate: null, backdropPath: null });

function season(fields: MediaDetailsFields<SeasonExtra> = {}): MediaDetails<SeasonExtra> {
    return mediaDetails<SeasonExtra>({
        type: 'season',
        ref: '95396:1',
        title: 'Season 1',
        number: 1,
        backdropPath: '/severance.jpg',
        children: [GOOD_NEWS, HALF_LOOP],
        ...fields,
        extra: { showRef: '95396', showTitle: 'Severance', ...fields.extra },
    });
}

function page(details: MediaDetails<SeasonExtra> = season(), props: { totalRuntime?: number | null; episodeTimes?: Record<number, string> } = {}) {
    return shallowMount(SeasonDetails, {
        props: { season: details, totalRuntime: props.totalRuntime ?? null, watchProviders: null, episodeTimes: props.episodeTimes },
        global: {
            stubs: { ...titlePageStubs, Link: false, SpoilerBlur: false, MetaLine: false },
        },
    });
}

const protectSpoilers = () => setPreferences({ spoiler_protection: true });

describe('the episodes', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        setPageProps({ userStates: { 'episode:95396:1:1': userState({ watched: true, plays: 1, rating: 9 }) } });
        const details = season({
            year: 2022,
            posterPath: '/season-1.jpg',
            releaseDate: '2022-02-18',
            overview: 'Mark leads a team whose memories have been surgically divided.',
            cast: [credit({ personRef: '1', name: 'Adam Scott', role: 'Mark Scout', profilePath: '/adam.jpg', episodeCount: 9 })],
            children: [GOOD_NEWS, HALF_LOOP, episode(9, { releaseDate: '2022-04-08', extra: { runtime: 40, episodeType: 'finale' } })],
            extra: { prevSeason: { ref: '95396:0', number: 0, title: 'Specials' }, nextSeason: { ref: '95396:2', number: 2, title: 'Season 2' } },
        });

        const wrapper = mount(SeasonDetails, {
            props: {
                season: details,
                totalRuntime: 480,
                watchProviders: { region: 'US', link: null, stream: [{ name: 'Apple TV+', logoPath: '/apple.png' }], free: [], rent: [], buy: [] },
                episodeTimes: { 1: '2022-02-19T02:00:00Z' },
                playLink: { url: 'https://app.plex.tv/season/1', app: 'Plex', wholeShow: false, opensBeside: true },
            },
            global: { stubs: titlePageStubs },
        });

        await expectAccessible(wrapper);
    });

    it("codes each episode by the season's number and links it to its page", () => {
        const wrapper = page();

        expect(wrapper.text()).toContain('S01E01');
        expect(wrapper.text()).toContain('S01E02');
        expect(wrapper.find('a[href="/episode.details/95396/1/1"]').exists()).toBe(true);
    });

    it("falls back to the show's backdrop for an episode without a still of its own", () => {
        const stills = page()
            .findAll('img[alt=""]')
            .map((image) => image.attributes('src'));

        expect(stills).toEqual([expect.stringContaining('/good-news.jpg'), expect.stringContaining('/severance.jpg')]);
    });

    it('says when an episode airs, at what time where the broadcast slot is known, and how long it runs', () => {
        // Thursday 21:00 in New York; in UTC the slot is already Friday, and so is its date.
        const wrapper = page(season(), { episodeTimes: { 1: '2022-02-19T02:00:00Z' } });

        expect(wrapper.text()).toContain('February 19, 2022');
        expect(wrapper.text()).toContain('2:00 AM');
        expect(wrapper.text()).toContain('57min');
        expect(wrapper.text()).toContain('Air date unknown');
    });

    it("shows the viewer's rating on the episodes they rated", () => {
        setPageProps({ userStates: { 'episode:95396:1:1': userState({ rating: 9 }) } });

        expect(
            page()
                .findAllComponents(UserRatingBadge)
                .map((badge) => badge.props('rating')),
        ).toEqual([9]);
    });
});

describe('spoiler protection', () => {
    const blurred = (wrapper: ReturnType<typeof page>) => wrapper.findAllComponents(SpoilerBlur).map((blur) => blur.props('active'));

    it('blurs what the viewer has not watched, once they ask for it', () => {
        protectSpoilers();
        setPageProps({ userStates: { 'episode:95396:1:1': userState({ watched: true, plays: 1 }) } });

        const wrapper = page();

        expect(blurred(wrapper)).toEqual([false, true]);
        expect(wrapper.findAllComponents(EpisodeOverview).map((overview) => overview.props('blurred'))).toEqual([false, true]);
    });

    it('blurs nothing for a viewer who has not asked', () => {
        expect(blurred(page())).toEqual([false, false]);
    });

    it('reveals the one episode the viewer opens, and keeps the rest hidden', async () => {
        protectSpoilers();
        const wrapper = page();

        await nth(wrapper.findAllComponents(SpoilerBlur), 1).vm.$emit('reveal');

        expect(blurred(wrapper)).toEqual([true, false]);
    });
});

describe('around the season', () => {
    it('leads to the seasons on either side, under their show', () => {
        const arrows = page(
            season({
                extra: { prevSeason: { ref: '95396:0', number: 0, title: 'Specials' }, nextSeason: { ref: '95396:2', number: 2, title: 'Season 2' } },
            }),
        ).findAllComponents(NeighbourArrow);

        expect(arrows.map((arrow) => [arrow.props('direction'), arrow.props('href')])).toEqual([
            ['previous', '/season.details/95396/0'],
            ['next', '/season.details/95396/2'],
        ]);
    });

    it('offers no arrow past the last season', () => {
        const arrows = page(season({ extra: { prevSeason: { ref: '95396:0', number: 0, title: 'Specials' } } })).findAllComponents(NeighbourArrow);

        expect(arrows.map((arrow) => arrow.props('direction'))).toEqual(['previous']);
    });

    it('lists the season, its episodes and its whole watch time among the details', () => {
        const rows = page(season(), { totalRuntime: 480 }).findComponent(DetailsModal).props('rows');

        expect(rows.map((row) => [row.label, row.value])).toEqual([
            ['Season', '1'],
            ['Episodes', '2'],
            ['Total runtime', '8h 0min'],
            ['Release date', null],
        ]);
    });
});
