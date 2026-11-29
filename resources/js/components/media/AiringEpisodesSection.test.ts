import AiringEpisodesSection from '@/components/media/AiringEpisodesSection.vue';
import SpoilerBlur from '@/components/media/SpoilerBlur.vue';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { setPageProps, setPreferences } from '@/test/page';
import type { MediaSummary } from '@/types/media';
import { shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

const episode = (ref: string, number: number, releaseDate: string | null, backdropPath: string | null = null): MediaSummary =>
    mediaSummary({ type: 'episode', ref, title: `Episode ${number}`, number, releaseDate, backdropPath, extra: { seasonNumber: 2 } });

const LAST = episode('95396:2:4', 4, '2026-10-03', '/woe.jpg');
const NEXT = episode('95396:2:5', 5, '2026-10-17');

function section(last: MediaSummary | null, next: MediaSummary | null, episodeTimes?: Record<string, string>) {
    return shallowMount(AiringEpisodesSection, {
        props: { last, next, showBackdrop: '/severance.jpg', episodeTimes },
        global: { stubs: { Link: false, MetaLine: false, SpoilerBlur: false } },
    });
}

describe('AiringEpisodesSection', () => {
    it('sets the latest episode before the next one, each with its code and how far off it is', () => {
        const text = section(LAST, NEXT).text();

        expect(text).toMatch(
            /Latest episode.*S02E04.*Episode 4.*October 3, 2026.*last week.*Next episode.*S02E05.*Episode 5.*October 17, 2026.*in 6 days/,
        );
    });

    it('drops the side the show has no episode for, and the section with neither', () => {
        expect(section(null, NEXT).text()).not.toContain('Latest episode');
        expect(section(null, null).find('section').exists()).toBe(false);
    });

    it('adds the hour of the broadcast once it is known', () => {
        expect(section(null, NEXT, { '95396:2:5': '2026-10-17T01:00:00Z' }).text()).toContain('1:00 AM');
    });

    it("falls back to the show's backdrop for an episode without a still", () => {
        const stills = section(LAST, NEXT)
            .findAll('img')
            .map((image) => image.attributes('src'));

        expect(stills).toEqual([expect.stringContaining('/woe.jpg'), expect.stringContaining('/severance.jpg')]);
    });

    it('keeps the still of an unwatched episode blurred for a viewer who protects spoilers', () => {
        setPreferences({ spoiler_protection: true });
        setPageProps({ userStates: { 'episode:95396:2:4': userState({ watched: true, plays: 1 }) } });

        expect(
            section(LAST, NEXT)
                .findAllComponents(SpoilerBlur)
                .map((blur) => blur.props('active')),
        ).toEqual([false, true]);
    });
});
