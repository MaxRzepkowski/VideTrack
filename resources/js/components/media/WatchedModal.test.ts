import WatchedModal from '@/components/media/WatchedModal.vue';
import { absorbUserStates } from '@/composables/useMediaActions';
import { useMediaModals } from '@/composables/useMediaModals';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { answerConfirm } from '@/test/confirm';
import { buttonNamed, buttonTexts, screen } from '@/test/dom';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { answerWith, sent } from '@/test/http';
import { nth } from '@/test/lists';
import { setPageProps } from '@/test/page';
import type { UserMediaState } from '@/types/generated';
import type { MediaSummary } from '@/types/media';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const history: { plays: unknown[]; cycles: unknown[] } = { plays: [], cycles: [] };

vi.mock('@/lib/http', () => import('@/test/http'));
vi.mock('@/composables/useConfirm', () => import('@/test/confirm'));

let wrapper: VueWrapper;

beforeEach(() => {
    vi.useFakeTimers({ now: new Date('2026-10-10T12:00:00Z'), toFake: ['Date'] });
    useMediaTypes();
    setPageProps({ auth: { user: { id: 1, name: 'Alex', username: 'alex', preferences: { timezone: 'UTC' } } } });
    history.plays = [];
    history.cycles = [];
    // Reads answer with the history above; every write lands.
    answerWith((url) => {
        const data = url.includes('plays.index') ? history.plays : url.includes('cycles.index') ? history.cycles : {};

        return new Response(JSON.stringify({ data, states: {} }), { status: 200 });
    });
    wrapper = mount(WatchedModal);
});

afterEach(() => {
    useMediaModals().close();
    wrapper.unmount();
    vi.useRealTimers();
});

async function open(media: MediaSummary, state: Partial<UserMediaState> = {}, tab: 'watched' | 'dropped' = 'watched'): Promise<void> {
    absorbUserStates({ [`${media.type}:${media.ref}`]: userState(state) });
    useMediaModals().openWatched(media, tab);
    await flushPromises();
}

const button = (text: string) => buttonNamed(screen(), text);

/** A row under the one action, by its name: its line says what it does after it. */
function row(label: string) {
    const found = screen()
        .findAll('button')
        .find((candidate) => candidate.find('span.font-semibold').exists() && candidate.find('span.font-semibold').text() === label);

    if (!found) {
        throw new Error(`No row "${label}"`);
    }

    return found;
}

const writes = () => sent.filter((call) => call.method !== undefined && call.method !== 'GET');
const reads = (route: string) => sent.filter((call) => call.url.includes(route));

const movie = mediaSummary({ type: 'movie', ref: 'm1', title: 'Heat', releaseDate: '1995-12-15' });
const book = mediaSummary({ type: 'book', ref: 'b1', title: 'Dune', progressTotal: 400 });
const game = mediaSummary({ type: 'game', ref: 'g1', title: 'Hades' });
const show = mediaSummary({ type: 'show', ref: 's1', title: 'Severance' });

describe('completing', () => {
    it('marks a film watched now and closes', async () => {
        await open(movie);

        await button('Mark as watched').trigger('click');
        await flushPromises();

        expect(writes()).toEqual([
            {
                url: '/ui.media.plays.store/movie/m1',
                method: 'POST',
                body: { watched_at: 'now', amount: null, new_attempt: false, merge_hours: true },
            },
        ]);
        expect(useMediaModals().modals.watched).toBeNull();
    });

    it('dates the play to the release', async () => {
        await open(movie);

        // The action's right side picks when.
        await screen().find('button[aria-label="Change the date"]').trigger('keydown', { key: 'Enter' });
        await flushPromises();
        await screen()
            .findAll('[role=menuitem]')
            .find((item) => item.text() === 'Release date')!
            .trigger('click');
        await flushPromises();

        expect(screen().find('button[aria-label="Change the date"]').text()).toBe('Dec 15');

        await button('Mark as watched').trigger('click');

        expect(nth(writes(), 0).body).toMatchObject({ watched_at: 'release' });
    });

    it('starts an untouched show on its first episode', async () => {
        await open(show);

        await button('Watch the first episode').trigger('click');

        expect(writes()[0]).toMatchObject({ url: '/ui.media.plays.store/show/s1', body: { watched_at: 'now', next_episode: true } });
    });
});

describe('the counter', () => {
    it('saves the page a book is on', async () => {
        await open(book, { status: 'in_progress', progress: 10 });

        await screen().find('input[type="number"]').setValue('120');
        await button('Save progress').trigger('click');

        expect(writes()).toEqual([{ url: '/ui.media.progress.update/book/b1', method: 'PUT', body: { set: 120 } }]);
    });

    it('takes a page typed as a percent of the book', async () => {
        await open(book, { status: 'in_progress', progress: 10 });

        await button('Percent').trigger('click');
        await screen().find('input[type="number"]').setValue('50');
        await button('Save progress').trigger('click');

        expect(nth(writes(), 0).body).toEqual({ set: 200 });
    });

    it("adds a game session's hours", async () => {
        await open(game, { status: 'in_progress', progress: 60 });

        expect(screen().find('label').text()).toBe('Hours in this session');

        await screen().find('input[type="number"]').setValue('1.5');
        await button('Add session').trigger('click');

        expect(nth(writes(), 0).body).toEqual({ add: 90 });
    });
});

describe('completing over a dropped attempt', () => {
    const dropped = { status: 'dropped' as const, latestDropped: true, progress: 0, droppedAmount: 120 };

    it("counts the dropped attempt's hours in, and leaves them out once told to", async () => {
        await open(game, dropped);
        await row('Mark as completed').trigger('click');

        expect((screen().find('input[type="number"]').element as HTMLInputElement).value).toBe('2');

        await button('Include the hours from the dropped attempt').trigger('click');

        expect((screen().find('input[type="number"]').element as HTMLInputElement).value).toBe('');

        await screen().find('input[type="number"]').setValue('3');
        await button('Mark as completed').trigger('click');

        expect(nth(writes(), 0)).toMatchObject({ url: '/ui.media.plays.store/game/g1', body: { amount: 180, merge_hours: false } });
    });

    it('takes the furthest page of a book instead of adding the attempts up', async () => {
        await open(book, { ...dropped, progress: 150, droppedAmount: 90 });
        await row('Mark as read').trigger('click');

        expect((screen().find('input[type="number"]').element as HTMLInputElement).value).toBe('150');
        expect(screen().text()).not.toContain('Include the hours from the dropped attempt');
    });
});

describe('a session', () => {
    it('writes nothing for a game session left empty', async () => {
        await open(game, { status: 'in_progress', progress: 60 });

        await button('Add session').trigger('click');

        expect(writes()).toEqual([]);
        expect(useMediaModals().modals.watched).not.toBeNull();
    });

    it('takes a book back to its first page', async () => {
        await open(book, { status: 'in_progress', progress: 10 });

        await screen().find('input[type="number"]').setValue('0');
        await button('Save progress').trigger('click');

        expect(writes()).toEqual([{ url: '/ui.media.progress.update/book/b1', method: 'PUT', body: { set: 0 } }]);
    });

    it('says a session on a finished game starts another playthrough', async () => {
        await open(game, { watched: true, plays: 1, progress: 0 });
        await row('Add session').trigger('click');

        expect(screen().text()).toContain('This starts another playthrough.');
    });

    it('puts a title on hold', async () => {
        await open(game, { status: 'in_progress', progress: 60 });

        await row('Put on hold').trigger('click');

        expect(writes()).toEqual([
            { url: '/ui.media.status.update/game/g1', method: 'PUT', body: { status: 'on_hold', amount: null, dropped_at: null } },
        ]);
        expect(useMediaModals().modals.watched).toBeNull();
    });
});

describe('a finished show', () => {
    const finished = { watched: true, plays: 9, watchedEpisodes: 9, airedEpisodes: 9, cycle: 1 };

    it('offers to start over, keeping the history', async () => {
        await open(show, finished);

        expect(screen().text()).toContain('Your history and statistics stay. The progress starts from zero.');

        await button('Watch again').trigger('click');

        expect(writes()).toEqual([{ url: '/ui.media.cycles.store/show/s1', method: 'POST', body: undefined }]);
    });

    it("reads the show's cycles only once it has been started over", async () => {
        await open(show, finished);
        expect(reads('cycles.index')).toEqual([]);

        await open(mediaSummary({ type: 'show', ref: 's2', title: 'Dark' }), { ...finished, cycle: 2, watched: false, watchedEpisodes: 3 });
        expect(reads('cycles.index')).toHaveLength(1);
    });

    it('leaves a watched season nothing to mark, only to unmark', async () => {
        await open(mediaSummary({ type: 'season', ref: 's1:1', title: 'Season 1' }), finished);

        const labels = buttonTexts(screen());

        expect(labels.some((label) => label.startsWith('Mark as watched'))).toBe(false);
        expect(row('Mark as unwatched').exists()).toBe(true);
    });
});

describe('a status that changes while the dialog is open', () => {
    it('shows the history as it now stands', async () => {
        history.plays = [{ id: 7, watchedAt: '2026-10-01T20:00:00Z', outcome: 'completed', amount: null, cycle: 1, source: null }];
        await open(movie, { watched: true, plays: 1 });
        await row('History').trigger('click');

        history.plays = [...history.plays, { id: 8, watchedAt: '2026-10-09T21:00:00Z', outcome: 'dropped', amount: null, cycle: 1, source: null }];
        absorbUserStates({ 'movie:m1': userState({ watched: true, plays: 1, status: 'dropped' }) });
        await flushPromises();

        expect(screen().text()).toContain('Oct 9, 2026');
    });
});

describe('the steps', () => {
    it('opens a step from its row, names it, and comes back without writing', async () => {
        await open(game, { status: 'in_progress', progress: 60 });

        await row('Drop').trigger('click');

        expect(screen().text()).toContain('Drop this title');
        expect(screen().find('button[aria-label="Back"]').exists()).toBe(true);

        await screen().find('button[aria-label="Back"]').trigger('click');

        expect(button('Add session').exists()).toBe(true);
        expect(writes()).toEqual([]);
    });

    it("corrects a game's total in a step of its own, overwriting it", async () => {
        await open(game, { status: 'in_progress', progress: 60 });

        await row('Correct the total').trigger('click');
        await screen().find('input[type="number"]').setValue('2');
        await button('Save').trigger('click');

        expect(writes()).toEqual([{ url: '/ui.media.progress.update/game/g1', method: 'PUT', body: { set: 120 } }]);
    });
});

describe('what asks first', () => {
    it('throws the open attempt away only once confirmed', async () => {
        await open(game, { status: 'in_progress', progress: 60 });

        answerConfirm.mockResolvedValueOnce(false);
        await row('Remove progress').trigger('click');
        await flushPromises();

        expect(writes()).toEqual([]);

        await row('Remove progress').trigger('click');
        await flushPromises();

        expect(writes()[0]).toMatchObject({ url: '/ui.media.status.update/game/g1', body: { discard_progress: true } });
    });

    it('marks a show unwatched only once confirmed, saying how many episodes lose their plays', async () => {
        await open(show, { watched: true, watchedEpisodes: 9, airedEpisodes: 9, plays: 9, cycle: 1 });

        answerConfirm.mockResolvedValueOnce(false);
        await row('Mark as unwatched').trigger('click');
        await flushPromises();

        expect(answerConfirm).toHaveBeenCalledWith(expect.objectContaining({ message: 'This deletes the plays of 9 episodes from your history.' }));
        expect(writes()).toEqual([]);

        await row('Mark as unwatched').trigger('click');
        await flushPromises();

        expect(writes()).toEqual([{ url: '/ui.media.plays.destroy/show/s1', method: 'DELETE', body: undefined }]);
    });

    it('removes a history entry once confirmed, and reads the history again', async () => {
        history.plays = [
            { id: 7, watchedAt: '2026-10-01T20:00:00Z', outcome: 'completed', amount: null, cycle: 1 },
            { id: 8, watchedAt: '2026-09-01T20:00:00Z', outcome: 'completed', amount: null, cycle: 1 },
        ];
        await open(movie, { watched: true, plays: 2 });

        await row('History').trigger('click');
        await screen().find('button[aria-label="Remove this play"]').trigger('click');
        await flushPromises();

        expect(writes()).toEqual([{ url: '/ui.plays.destroy/7', method: 'DELETE', body: undefined }]);
        expect(reads('plays.index')).toHaveLength(2);
        expect(useMediaModals().modals.watched).not.toBeNull();
    });
});

describe('the history', () => {
    it('closes once its last entry is removed', async () => {
        history.plays = [{ id: 7, watchedAt: '2026-10-01T20:00:00Z', outcome: 'completed', amount: null, cycle: 1 }];
        await open(movie, { watched: true, plays: 1 });

        await row('History').trigger('click');
        await screen().find('button[aria-label="Remove this play"]').trigger('click');
        await flushPromises();

        expect(useMediaModals().modals.watched).toBeNull();
    });

    it('undoes the newest reset of a show once confirmed, saying how many plays go', async () => {
        const cycle = { startedAt: null, watchedEpisodes: 3, airedEpisodes: 9, completed: false, firstPlayAt: null, lastPlayAt: null };

        history.cycles = [
            { ...cycle, number: 2, plays: 3, isActive: true, canCancel: true },
            { ...cycle, number: 1, plays: 9, isActive: false, canCancel: false },
        ];
        await open(show, { watchedEpisodes: 3, airedEpisodes: 9, plays: 12, cycle: 2 });

        await row('Watch cycles').trigger('click');
        await row('Undo the reset').trigger('click');
        await flushPromises();

        expect(answerConfirm).toHaveBeenCalledWith(
            expect.objectContaining({ message: 'This deletes 3 plays of this cycle; the previous one stays untouched.' }),
        );
        expect(writes()).toEqual([{ url: '/ui.media.cycles.destroy/show/s1', method: 'DELETE', body: undefined }]);
        expect(useMediaModals().modals.watched).toBeNull();
    });
});

describe('a status already on', () => {
    it('opens on taking it off: resuming a hold, removing a drop', async () => {
        await open(movie, { status: 'on_hold' });

        await button('Resume').trigger('click');

        expect(writes()[0]).toMatchObject({ url: '/ui.media.status.update/movie/m1', body: { status: null } });

        await open(mediaSummary({ type: 'movie', ref: 'm2', title: 'Ronin' }), { status: 'dropped' });
        await button('Remove status').trigger('click');

        expect(writes()[1]).toMatchObject({ url: '/ui.media.status.update/movie/m2', body: { status: null } });
    });

    it('drops with the moment it happened', async () => {
        await open(movie, {}, 'dropped');

        await button('Drop this title').trigger('click');

        expect(writes()[0]).toMatchObject({ body: { status: 'dropped', amount: null, dropped_at: 'now' } });
    });
});

describe('what axe reads', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        // A show in its second cycle, halfway through, with the cycles behind it: progress, the action and every row under it.
        history.cycles = [
            {
                number: 2,
                plays: 4,
                isActive: true,
                canCancel: true,
                startedAt: '2026-09-15T20:00:00Z',
                watchedEpisodes: 4,
                airedEpisodes: 9,
                completed: false,
                firstPlayAt: null,
                lastPlayAt: null,
            },
            {
                number: 1,
                plays: 9,
                isActive: false,
                canCancel: false,
                startedAt: null,
                watchedEpisodes: 9,
                airedEpisodes: 9,
                completed: true,
                firstPlayAt: null,
                lastPlayAt: null,
            },
        ];
        await open(show, { status: 'in_progress', watchedEpisodes: 4, airedEpisodes: 9, plays: 13, cycle: 2 });

        await expectAccessible(screen().get('[role="dialog"]'));
    });
});

describe('mounted already open', () => {
    it("reads the title's plays at once, as the layout mounts it on its first open", async () => {
        wrapper.unmount();
        const movie = mediaSummary({ type: 'movie' });
        absorbUserStates({ [`${movie.type}:${movie.ref}`]: userState({ watched: true, plays: 1 }) });
        useMediaModals().openWatched(movie);

        wrapper = mount(WatchedModal);
        await flushPromises();

        expect(reads('plays.index')).toHaveLength(1);
    });
});
