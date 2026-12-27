import MediaStatusPanel from '@/components/media/MediaStatusPanel.vue';
import { useMediaModals } from '@/composables/useMediaModals';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { reloadAtOnce, sent } from '@/test/http';
import { setPageProps } from '@/test/page';
import type { PlayLink, UserMediaState } from '@/types/generated';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/http', () => import('@/test/http'));

beforeEach(() => {
    useMediaTypes();
    reloadAtOnce();
});

afterEach(() => useMediaModals().close());

/** The first row's words, for a title of this type in this state. */
function statusRow(type: string, state: Partial<UserMediaState>): string {
    return card(type, state).find('button').text();
}

function card(type: string, state: Partial<UserMediaState>) {
    setPageProps({ userLists: [{ id: 5, systemKey: 'watchlist', itemCount: 0 }], userStates: { [`${type}:1`]: userState(state) } });

    return mount(MediaStatusPanel, { props: { media: mediaSummary({ type, ref: '1' }) } });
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

    it('names a reading in progress for a book', () => {
        expect(statusRow('book', { status: 'in_progress', progress: 40 })).toContain('Reading');
    });

    it("distinguishes a season's own hold from the same hold inherited from its show", () => {
        const held = { status: 'on_hold', rootStatus: 'on_hold', watchedEpisodes: 2, airedEpisodes: 8 } as const;

        expect(statusRow('season', { ...held, statusInherited: true })).toContain('On hold with the show');

        const own = statusRow('season', held);
        expect(own).toContain('On hold');
        expect(own).not.toContain('with the show');
    });

    it('names the cycle a show is in once it has been started over', () => {
        expect(statusRow('show', { watchedEpisodes: 3, airedEpisodes: 10, cycle: 2 })).toContain('Cycle 2');
        expect(statusRow('show', { watchedEpisodes: 3, airedEpisodes: 10, cycle: 1 })).not.toContain('Cycle');
    });

    it('shows the date of a single viewing, and how many there were once there are more', () => {
        expect(statusRow('movie', { watched: true, plays: 1, watchedAt: '2026-10-01T20:00:00Z' })).toContain('Oct 1, 2026');
        expect(statusRow('movie', { watched: true, plays: 2, completedCycles: 2, watchedAt: '2026-10-01T20:00:00Z' })).toContain('2 plays');
    });

    it('keeps the hours sunk into a dropped game beside it, and when it was dropped', () => {
        const row = statusRow('game', { status: 'dropped', droppedAmount: 150, droppedAt: '2026-09-20T18:00:00Z' });

        expect(row).toContain('Dropped');
        expect(row).toContain('2.5h');
        expect(row).toContain('Sep 20, 2026');
    });

    it('counts the episodes of a show under way', () => {
        expect(card('show', { watchedEpisodes: 3, airedEpisodes: 10 }).text()).toContain('3 of 10 episodes watched');
    });

    it('reads a cycle just started as under way, before its first episode', () => {
        const started = card('show', { watchedEpisodes: 0, airedEpisodes: 10, cycle: 2, inProgress: true }).text();

        expect(started).toContain('In progress');
        expect(started).toContain('Cycle 2');
        expect(started).toContain('0 of 10 episodes watched');
    });

    it('offers to change a status that is set, and reads as its action while none is', () => {
        expect(statusRow('movie', { watched: true })).toContain('Change status');
        expect(statusRow('movie', {})).not.toContain('Change status');
    });

    it('opens the dialog on the title', async () => {
        await card('game', { status: 'dropped' }).find('button').trigger('click');

        expect(useMediaModals().modals.watched).toMatchObject({ type: 'game' });
    });

    it('marks an untouched title watched now on a right-click, and leaves a watched one alone', async () => {
        await card('movie', {}).find('button').trigger('contextmenu');
        await flushPromises();

        expect(sent).toEqual([
            {
                url: '/ui.media.plays.store/movie/1',
                method: 'POST',
                body: { watched_at: 'now', amount: null },
            },
        ]);

        sent.splice(0);
        await card('movie', { watched: true, plays: 1 }).find('button').trigger('contextmenu');
        await flushPromises();

        expect(sent).toEqual([]);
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
