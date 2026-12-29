import WatchNextPanel from '@/components/media/WatchNextPanel.vue';
import { episodePointer, mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { reloadAtOnce, sent } from '@/test/http';
import { setPageProps } from '@/test/page';
import type { UserMediaState } from '@/types/generated';
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/http', () => import('@/test/http'));

beforeEach(() => {
    useMediaTypes();
    reloadAtOnce();
});

const NEXT = episodePointer({ seasonNumber: 2, number: 5 });

function panel(type: 'show' | 'season', state: Partial<UserMediaState>, number: number | null = null) {
    setPageProps({ userStates: { [`${type}:1`]: userState(state) } });

    return mount(WatchNextPanel, { props: { media: mediaSummary({ type, ref: '1', number }) } });
}

describe('WatchNextPanel', () => {
    it('stays away until something is watched, so a fresh show offers one way to start', () => {
        expect(panel('show', { nextEpisode: NEXT, watchedEpisodes: 0 }).find('button').exists()).toBe(false);
        expect(panel('show', { nextEpisode: null, watchedEpisodes: 9 }).find('button').exists()).toBe(false);
    });

    it('names the episode it would log', () => {
        expect(panel('show', { nextEpisode: NEXT, watchedEpisodes: 4 }).text()).toContain('S02E05');
    });

    it("takes the season's own number inside a season, where the gap carries none", () => {
        const next = episodePointer({ seasonNumber: null, number: 5 });

        expect(panel('season', { nextEpisode: next, watchedEpisodes: 4 }, 3).text()).toContain('S03E05');
    });

    it('logs the next episode now, leaving which one to the server', async () => {
        await panel('show', { nextEpisode: NEXT, watchedEpisodes: 4 }).find('button').trigger('click');
        await flushPromises();

        expect(sent).toEqual([expect.objectContaining({ url: '/ui.media.plays.store/show/1', method: 'POST' })]);
        expect(sent[0]?.body).toMatchObject({ watched_at: 'now', next_episode: true });
    });
});

it('names the next printed issue and lets the server advance the series', async () => {
    setPageProps({
        userStates: {
            'comic:42': userState({
                watchedEpisodes: 1,
                nextEpisode: episodePointer({ type: 'issue', seasonNumber: null, number: 2, ref: '42:98', issueNumber: '0' }),
            }),
        },
    });
    const wrapper = mount(WatchNextPanel, {
        props: {
            media: mediaSummary({ type: 'comic', ref: '42' }),
        },
    });
    expect(wrapper.text()).toContain('#0');
    await wrapper.find('button').trigger('click');
    await flushPromises();
    expect(sent[0]?.body).toEqual({ watched_at: 'now', next_issue: true });
});
