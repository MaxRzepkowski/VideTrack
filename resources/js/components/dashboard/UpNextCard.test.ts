import UpNextCard from '@/components/dashboard/UpNextCard.vue';
import UserRatingBadge from '@/components/media/UserRatingBadge.vue';
import { useMediaActions } from '@/composables/useMediaActions';
import { mediaSummary, upNextEntry, useMediaTypes, userState } from '@/test/factories';
import { answerWith, landed, reloadAtOnce } from '@/test/http';
import { setPageProps, setPreferences } from '@/test/page';
import type { UpNextEntry } from '@/types/media';
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/http', () => import('@/test/http'));

beforeEach(() => {
    useMediaTypes();
    reloadAtOnce();
});

const SECOND = mediaSummary({ type: 'episode', ref: '95396:1:2', title: 'Half Loop', number: 2, extra: { seasonNumber: 1 } });

function card(entry: UpNextEntry = upNextEntry()) {
    return mount(UpNextCard, {
        props: { entry },
        global: { stubs: { Link: false, MediaActionBar: true, CardBusyOverlay: true, EpisodeProgressBar: true } },
    });
}

// The episode code rides on the poster.
const code = (wrapper: ReturnType<typeof card>) => wrapper.find('.aspect-poster').text();

describe('UpNextCard', () => {
    it('opens the season by default, and the episode or the show where the viewer asked for them', () => {
        expect(card().find('a').attributes('href')).toBe('/season.details/95396/1');

        setPreferences({ up_next_target: 'episode' });
        expect(card().find('a').attributes('href')).toBe('/episode.details/95396/1/1');

        setPreferences({ up_next_target: 'show' });
        expect(card().find('a').attributes('href')).toBe('/show.details/95396');
    });

    it('names the episode by its code, and says which episode of the show it is and how many are left', () => {
        const wrapper = card(upNextEntry({ position: 4, airedEpisodes: 9, remainingEpisodes: 6 }));

        expect(code(wrapper)).toContain('S01E01');
        expect(wrapper.text()).toContain('Episode 4 of 9');
        expect(wrapper.text()).toContain('6 remaining');
    });

    it("shows the viewer's rating of the episode, and no badge before they rate it", () => {
        expect(card().findComponent(UserRatingBadge).exists()).toBe(false);

        setPageProps({ userStates: { 'episode:95396:1:1': userState({ rating: 8 }) } });

        expect(card().findComponent(UserRatingBadge).props('rating')).toBe(8);
    });

    it('keeps the episode it was marked on until the loader lifts, then turns to the next one at once', async () => {
        // The loader holds on for a moment after the answer: its timers run on the test's clock, from the frozen instant.
        vi.useFakeTimers({ now: Date.now(), toFake: ['Date', 'setTimeout', 'clearTimeout'] });
        let land: (response: Response) => void = () => undefined;
        answerWith(() => new Promise((resolve) => (land = resolve)));
        const first = upNextEntry();
        const wrapper = card(first);

        useMediaActions().markWatchedIfUntouched(first.episode);
        await flushPromises();
        // The answer's reload hands the card the next episode while the loader is still up.
        await wrapper.setProps({ entry: upNextEntry({ episode: SECOND, position: 2 }) });

        expect(code(wrapper)).toContain('S01E01');

        land(landed());
        await flushPromises();
        vi.runAllTimers();
        await flushPromises();

        expect(code(wrapper)).toContain('S01E02');
        expect(wrapper.text()).toContain('Episode 2 of 10');
    });
});
