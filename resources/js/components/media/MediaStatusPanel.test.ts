import MediaStatusPanel from '@/components/media/MediaStatusPanel.vue';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { setPageProps } from '@/test/page';
import type { PlayLink, UserMediaState } from '@/types/generated';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

/** The first row's words, for a title of this type in this state. */
function statusRow(type: string, state: Partial<UserMediaState>): string {
    setPageProps({ userLists: [{ id: 5, systemKey: 'watchlist', itemCount: 0 }], userStates: { [`${type}:1`]: userState(state) } });

    return mount(MediaStatusPanel, { props: { media: mediaSummary({ type, ref: '1' }) } })
        .find('button')
        .text();
}

describe('MediaStatusPanel', () => {
    it('names the state in the order every surface reads it', () => {
        expect(statusRow('game', { watched: true, status: 'in_progress' })).toContain('Playing');
        expect(statusRow('season', { status: 'dropped', statusInherited: true })).toContain('Dropped with the show');
        expect(statusRow('show', { watchedEpisodes: 3, airedEpisodes: 10 })).toContain('In progress');
        expect(statusRow('movie', { watched: true })).toContain('Watched');
    });

    it('reads as its action while nothing is set, and as the backlog once it is on it', () => {
        expect(statusRow('movie', {})).toContain('Mark as watched');
        expect(statusRow('movie', { listIds: [5] })).toContain('Backlog');
    });

    it('leaves the play button out without a link', () => {
        expect(panel(null).find('a').exists()).toBe(false);
    });

    it('opens the title in the app, named in the button', () => {
        const button = panel({ url: 'app-one://title/1', app: 'App One', wholeShow: false, opensBeside: false }).find('a');

        expect(button.attributes('href')).toBe('app-one://title/1');
        expect(button.attributes('aria-label')).toBe('Play in App One');
        expect(button.attributes('target')).toBeUndefined();
    });

    it('says when the app opens the show rather than this season or episode', () => {
        expect(panel({ url: 'app-one://show/1', app: 'App One', wholeShow: true, opensBeside: false }).find('a').attributes('aria-label')).toBe(
            'Open the show in App One',
        );
    });

    it('opens a web app beside the page instead of in its place', () => {
        const button = panel({ url: 'https://app.example.com/title/1', app: 'App Web', wholeShow: false, opensBeside: true }).find('a');

        expect(button.attributes('target')).toBe('_blank');
        expect(button.attributes('rel')).toBe('noopener');
    });
});

function panel(playLink: PlayLink | null) {
    setPageProps({ userLists: [], userStates: { 'movie:1': userState({}) } });

    return mount(MediaStatusPanel, { props: { media: mediaSummary({ type: 'movie', ref: '1' }), playLink } });
}
