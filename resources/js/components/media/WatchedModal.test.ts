import WatchedModal from '@/components/media/WatchedModal.vue';
import { absorbUserStates } from '@/composables/useMediaActions';
import { useMediaModals } from '@/composables/useMediaModals';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { answerConfirm } from '@/test/confirm';
import { buttonNamed, buttonTexts, screen } from '@/test/dom';
import { episodePointer, mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { answerWith, sent } from '@/test/http';
import { nth } from '@/test/lists';
import { setPageProps, setPreferences } from '@/test/page';
import type { EarlierRun, UserMediaState, WatchCycleSummary } from '@/types/generated';
import type { MediaSummary } from '@/types/media';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { toast } from 'vue-sonner';

const history: { plays: unknown[]; cycles: WatchCycleSummary[]; earlier: EarlierRun | null } = { plays: [], cycles: [], earlier: null };

vi.mock('@/lib/http', () => import('@/test/http'));
vi.mock('@/composables/useConfirm', () => import('@/test/confirm'));

let wrapper: VueWrapper;

beforeEach(() => {
    vi.useFakeTimers({ now: new Date('2026-10-10T12:00:00Z'), toFake: ['Date'] });
    useMediaTypes();
    setPageProps({ auth: { user: { id: 1, name: 'Alex', username: 'alex', preferences: { timezone: 'UTC' } } } });
    history.plays = [];
    history.cycles = [];
    history.earlier = null;
    // Reads answer with the history above; every write lands.
    answerWith((url) => {
        if (url.includes('plays.earlier')) return new Response(JSON.stringify({ data: history.earlier }), { status: 200 });
        const data = url.includes('plays.index') ? history.plays : url.includes('cycles.index') ? history.cycles : {};

        return new Response(JSON.stringify({ data, states: {} }), { status: 200 });
    });
    wrapper = mount(WatchedModal);
});

afterEach(() => {
    useMediaModals().close();
    wrapper.unmount();
    vi.restoreAllMocks();
    vi.useRealTimers();
});

async function open(media: MediaSummary, state: Partial<UserMediaState> = {}): Promise<void> {
    absorbUserStates({ [`${media.type}:${media.ref}`]: userState(state) });
    useMediaModals().openWatched(media);
    await flushPromises();
}

const button = (text: string) => buttonNamed(screen(), text);
const back = () => screen().find('button[aria-label="Back"]').trigger('click');

/** A row under the one action, by its name: its line says what it does after it. */
function row(label: string) {
    const found = screen()
        .findAll('button, a')
        .find((candidate) => candidate.find('span.font-semibold').exists() && candidate.find('span.font-semibold').text() === label);

    if (!found) {
        throw new Error(`No row "${label}"`);
    }

    return found;
}

/** Picks when on the action's right side. */
async function pickWhen(option: string): Promise<void> {
    await screen().find('button[aria-label="Change the date"]').trigger('keydown', { key: 'Enter' });
    await flushPromises();
    await screen()
        .findAll('[role=menuitem]')
        .find((item) => item.text() === option)!
        .trigger('click');
    await flushPromises();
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
                body: { watched_at: 'now', amount: null },
            },
        ]);
        expect(useMediaModals().modals.watched).toBeNull();
    });

    it('dates the play to the release', async () => {
        await open(movie);

        await pickWhen('Release date');

        expect(screen().find('button[aria-label="Change the date"]').text()).toBe('Dec 15');

        await button('Mark as watched').trigger('click');

        expect(nth(writes(), 0).body).toMatchObject({ watched_at: 'release' });
    });

    it('marks a film watched on a day nobody remembers', async () => {
        await open(movie);

        await pickWhen("I don't remember");

        expect(screen().find('button[aria-label="Change the date"]').text()).toBe("I don't remember");
        expect(screen().find('input[type="datetime-local"]').exists()).toBe(false);

        await button('Mark as watched').trigger('click');

        expect(nth(writes(), 0).body).toEqual({ watched_at: 'unknown', amount: null });
    });

    it('waits for a date of its own while the field is empty, and takes the one typed then', async () => {
        await open(movie);
        await pickWhen('Specific date');

        await screen().find('input[type="datetime-local"]').setValue('');
        expect(button('Mark as watched').attributes('disabled')).toBeDefined();

        await screen().find('input[type="datetime-local"]').setValue('2026-10-01T20:00');
        expect(button('Mark as watched').attributes('disabled')).toBeUndefined();
        await button('Mark as watched').trigger('click');

        expect(nth(writes(), 0).body).toMatchObject({ watched_at: '2026-10-01T20:00:00.000Z' });
    });

    it('explains a missing hour and requires a choice for a repeated hour', async () => {
        setPreferences({ timezone: 'Europe/Warsaw' });
        await open(movie);
        await pickWhen('Specific date');
        const input = screen().get('input[type="datetime-local"]');
        await input.setValue('2026-03-29T02:30');
        expect(input.attributes('aria-invalid')).toBe('true');
        expect(screen().get('[role="alert"]').text()).toContain('does not exist');
        expect(button('Mark as watched').attributes('disabled')).toBeDefined();

        await input.setValue('2025-10-26T02:30');
        expect(button('Mark as watched').attributes('disabled')).toBeDefined();
        const select = screen().get('select');
        expect(select.text()).toContain('GMT+02:00');
        expect(select.text()).toContain('GMT+01:00');
        await select.setValue('2025-10-26T00:30:00.000Z');
        expect(button('Mark as watched').attributes('disabled')).toBeUndefined();
        await input.setValue('2025-10-26T02:31');
        expect(button('Mark as watched').attributes('disabled')).toBeDefined();
        await select.setValue('2025-10-26T01:31:00.000Z');
        await button('Mark as watched').trigger('click');
        expect(nth(writes(), 0).body).toMatchObject({ watched_at: '2025-10-26T01:31:00.000Z' });
    });

    it('holds back the whole run of a show too while the date is missing', async () => {
        await open(show, { airedEpisodes: 8, remainingEpisodes: 8, watchedEpisodes: 0 });
        expect(row('Watch all 8 episodes').attributes('disabled')).toBeUndefined();

        await pickWhen('Specific date');
        await screen().find('input[type="datetime-local"]').setValue('');

        expect(row('Watch all 8 episodes').attributes('disabled')).toBeDefined();
        expect(
            screen()
                .findAll('button[disabled]')
                .map((held) => held.text()),
        ).toEqual([expect.stringContaining('Watch the first episode'), expect.stringContaining('Watch all 8 episodes')]);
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

    it('finishes the dropped attempt with its hours counted in, the drop replaced', async () => {
        await open(game, dropped);
        await row('Change status').trigger('click');
        await row('Completed').trigger('click');

        expect((screen().find('input[type="number"]').element as HTMLInputElement).value).toBe('2');
        expect(screen().text()).not.toContain('Include the hours');

        await screen().find('input[type="number"]').setValue('3');
        await button('Mark as completed').trigger('click');

        expect(nth(writes(), 0)).toMatchObject({ url: '/ui.media.plays.store/game/g1', body: { amount: 180 } });
    });

    it('reads a finished book to its last page', async () => {
        await open(book, { ...dropped, droppedAmount: 150 });
        await row('Change status').trigger('click');
        await row('Read').trigger('click');

        expect((screen().find('input[type="number"]').element as HTMLInputElement).value).toBe('400');
    });

    it('takes the page a book whose length is unknown was dropped at', async () => {
        await open(mediaSummary({ type: 'book', ref: 'b2', title: 'Notes' }), { ...dropped, droppedAmount: 150 });
        await row('Change status').trigger('click');
        await row('Read').trigger('click');

        expect((screen().find('input[type="number"]').element as HTMLInputElement).value).toBe('150');
    });
});

describe('a session', () => {
    it('has nothing to add for a game session left empty or at zero', async () => {
        await open(game, { status: 'in_progress', progress: 60 });
        expect(button('Add session').attributes('disabled')).toBeDefined();

        await screen().find('input[type="number"]').setValue('0');
        expect(button('Add session').attributes('disabled')).toBeDefined();

        await screen().find('input[type="number"]').setValue('1');
        expect(button('Add session').attributes('disabled')).toBeUndefined();
    });

    it('takes a book back to its first page', async () => {
        await open(book, { status: 'in_progress', progress: 10 });

        await screen().find('input[type="number"]').setValue('0');
        await button('Save progress').trigger('click');

        expect(writes()).toEqual([{ url: '/ui.media.progress.update/book/b1', method: 'PUT', body: { set: 0 } }]);
    });

    it('puts a title on hold from the statuses', async () => {
        await open(game, { status: 'in_progress', progress: 60 });

        await row('Change status').trigger('click');
        await row('On hold').trigger('click');

        expect(writes()).toEqual([
            { url: '/ui.media.status.update/game/g1', method: 'PUT', body: { status: 'on_hold', amount: null, dropped_at: null } },
        ]);
        expect(useMediaModals().modals.watched).toBeNull();
    });
});

describe('a finished show', () => {
    const finished = { watched: true, plays: 9, watchedEpisodes: 9, airedEpisodes: 9, cycle: 1 };

    it('offers to watch it from the start, keeping the history', async () => {
        await open(show, { ...finished, canStartOver: true });

        expect(screen().text()).toContain('A new cycle from the first episode');

        await row('Watch from the start').trigger('click');

        expect(writes()).toEqual([{ url: '/ui.media.attempts.store/show/s1', method: 'POST', body: {} }]);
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
    it('focuses the active status, the next field and each originating row on the way back', async () => {
        await open(game, { status: 'in_progress', progress: 60 });
        await row('Change status').trigger('click');
        await flushPromises();
        expect(document.activeElement).toBe(row('In progress').element);
        await row('Dropped').trigger('click');
        await flushPromises();
        expect(document.activeElement).toBe(screen().get('input[type="number"]').element);
        await back();
        await flushPromises();
        expect(document.activeElement).toBe(row('Dropped').element);
        await back();
        await flushPromises();
        expect(document.activeElement).toBe(row('Change status').element);
    });

    it('opens a list and a step from it, names them, and comes back the way it went without writing', async () => {
        await open(game, { status: 'in_progress', progress: 60 });

        await row('Change status').trigger('click');
        await row('Dropped').trigger('click');

        expect(button('Drop this title').exists()).toBe(true);
        expect(screen().text()).toContain('Saved in history as an unfinished attempt');

        await back();
        expect(row('In progress').attributes('aria-current')).toBe('true');

        await back();
        expect(button('Add session').exists()).toBe(true);
        expect(writes()).toEqual([]);
    });

    it("corrects a game's total in a step of its own, overwriting it", async () => {
        await open(game, { status: 'in_progress', progress: 60 });

        await row('Correct the total').trigger('click');
        await screen().find('input[type="number"]').setValue('');
        expect(button('Save').attributes('disabled')).toBeDefined();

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

        expect(writes()).toEqual([{ url: '/ui.media.plays.destroy/show/s1', method: 'DELETE', body: { cycle: 1 } }]);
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
            { ...cycle, number: 2, cycleId: 22, plays: 3, isActive: true, canCancel: true },
            { ...cycle, number: 1, plays: 9, isActive: false, canCancel: false },
        ];
        await open(show, { watchedEpisodes: 3, airedEpisodes: 9, plays: 12, cycle: 2, cycleId: 22 });

        await row('Watch cycles').trigger('click');
        await row('Undo the reset').trigger('click');
        await flushPromises();

        expect(answerConfirm).toHaveBeenCalledWith(
            expect.objectContaining({ message: 'This deletes 3 plays of this cycle; the previous one stays untouched.' }),
        );
        expect(writes()).toEqual([{ url: '/ui.media.cycles.destroy/show/s1', method: 'DELETE', body: { cycle: 2, cycle_id: 22 } }]);
        expect(useMediaModals().modals.watched).toBeNull();
    });
});

describe('correcting an entry of the history', () => {
    const entry = (overrides: object = {}) => ({
        id: 7,
        watchedAt: '2016-01-01T12:00:41Z',
        outcome: 'completed',
        amount: null,
        cycle: 1,
        source: null,
        ...overrides,
    });

    async function edit(media: MediaSummary, play: object, label: string): Promise<void> {
        history.plays = [play];
        await open(media, { watched: true, plays: 1, canStartOver: true });
        await row('History').trigger('click');
        await screen().find(`button[aria-label="${label}"]`).trigger('click');
        await flushPromises();
    }

    const when = () => screen().find('button[aria-label="Change the date"]').text();

    it('opens a step like the one that adds a viewing, on the date the entry has', async () => {
        await edit(movie, entry(), 'Change the date');

        expect(screen().text()).toContain('Jan 1, 2016, 12:00 PM');
        expect(when()).toBe('Jan 1');

        await pickWhen('Specific date');
        const field = screen().find<HTMLInputElement>('input[type="datetime-local"]');
        expect(field.element.value).toBe('2016-01-01T12:00');
        await field.setValue('2017-07-14T20:30');
        await button('Save').trigger('click');
        await flushPromises();

        expect(writes()).toEqual([{ url: '/ui.plays.update/7', method: 'PATCH', body: { watched_at: '2017-07-14T20:30:00.000Z' } }]);
        expect(useMediaModals().modals.watched).toBeNull();
    });

    it.each([
        ['Release date', 'release'],
        ["I don't remember", 'unknown'],
    ])('moves the entry to "%s"', async (option, word) => {
        await edit(movie, entry(), 'Change the date');

        await pickWhen(option);
        await button('Save').trigger('click');

        expect(writes()).toEqual([{ url: '/ui.plays.update/7', method: 'PATCH', body: { watched_at: word } }]);
    });

    it.each([entry(), entry({ watchedAt: null })])('writes nothing for an entry left as it was', async (play) => {
        await edit(movie, play, 'Change the date');

        await button('Save').trigger('click');

        expect(writes()).toEqual([]);
        expect(useMediaModals().modals.watched).toBeNull();
    });

    it('corrects the hours alone, and clears them when the field is emptied', async () => {
        await edit(game, entry({ amount: 600 }), 'Edit entry');
        await screen().find('input[type="number"]').setValue('12');
        await button('Save').trigger('click');
        expect(nth(writes(), 0).body).toEqual({ amount: 720 });

        useMediaModals().close();
        await flushPromises();
        await edit(game, entry({ amount: 2 }), 'Edit entry');
        await screen().find('input[type="number"]').setValue('');
        await button('Save').trigger('click');
        expect(nth(writes(), 1).body).toEqual({ amount: null });
    });

    it.each([2, 59, 61, 90])('leaves %i recorded minutes alone when only the date changes', async (amount) => {
        await edit(game, entry({ amount }), 'Edit entry');

        await pickWhen("I don't remember");
        await button('Save').trigger('click');

        expect(nth(writes(), 0).body).toEqual({ watched_at: 'unknown' });
    });

    it('goes back to the entry it came from, and leaves its date out of the next step', async () => {
        await edit(movie, entry(), 'Change the date');
        await pickWhen('Specific date');

        await back();
        await flushPromises();
        expect(document.activeElement?.getAttribute('data-status-row')).toBe('play-7');

        await row('Add a viewing').trigger('click');
        await row('Watched again').trigger('click');
        await flushPromises();
        expect(when()).toBe('Now');
    });

    it('knows which of two repeated hours the entry was in', async () => {
        setPreferences({ timezone: 'Europe/Warsaw' });
        await edit(movie, entry({ watchedAt: '2025-10-26T01:30:10Z' }), 'Change the date');

        await pickWhen('Specific date');
        await button('Save').trigger('click');

        expect(nth(writes(), 0).body).toEqual({ watched_at: '2025-10-26T01:30:00.000Z' });
    });
});

describe('changing the status', () => {
    const viewing = { id: 7, watchedAt: '2026-03-01T20:00:00+00:00', outcome: 'completed', amount: null, cycle: 1, source: null };
    const finished = { watched: true, plays: 1, watchedAt: viewing.watchedAt };
    const playthrough = { ...viewing, amount: 600 };

    it('waits for the history before changing the status of a watched film', async () => {
        let respond!: (response: Response) => void;
        const pending = new Promise<Response>((resolve) => (respond = resolve));
        answerWith(() => pending);
        await open(movie, finished);

        expect(row('Change status').attributes('disabled')).toBeDefined();
        respond(new Response(JSON.stringify({ data: [viewing] })));
        await flushPromises();
        expect(row('Change status').attributes('disabled')).toBeUndefined();
    });

    it('keeps the dialog open when another viewing arrived before the history was read', async () => {
        const error = vi.spyOn(toast, 'error').mockReturnValue(1);
        history.plays = [{ ...viewing, id: 8 }, viewing];
        await open(movie, finished);

        await row('Change status').trigger('click');

        expect(error).toHaveBeenCalledWith('Your history has changed. Reload the page and check the latest entry.');
        expect(row('Change status').exists()).toBe(true);
        expect(writes()).toEqual([]);
    });

    it('names the viewing whose removal the user confirmed', async () => {
        history.plays = [viewing];
        await open(movie, finished);
        await row('Change status').trigger('click');
        await row('On hold').trigger('click');
        await flushPromises();

        expect(writes()).toEqual([
            { url: '/ui.media.status.update/movie/m1', method: 'PUT', body: { status: 'on_hold', amount: null, dropped_at: null, play_id: 7 } },
        ]);
    });

    it('keeps the selected viewing even if another arrives while choosing the date', async () => {
        history.plays = [viewing];
        await open(movie, finished);
        await row('Change status').trigger('click');
        await row('Dropped').trigger('click');

        const newer = { ...viewing, id: 9, watchedAt: '2026-04-01T20:00:00+00:00' };
        history.plays = [newer, viewing];
        absorbUserStates({ 'movie:m1': userState({ watched: true, watchedAt: newer.watchedAt, plays: 2 }) });
        await flushPromises();
        await pickWhen('Original date');
        await button('Drop this title').trigger('click');

        expect(nth(writes(), 0).body).toEqual({ status: 'dropped', amount: null, dropped_at: '2026-03-01T20:00:00.000Z', play_id: 7 });
    });

    it('never sends an untargeted drop if a completion appeared while the step was open', async () => {
        const error = vi.spyOn(toast, 'error').mockReturnValue(1);
        await open(movie, { status: 'on_hold' });
        await row('Change status').trigger('click');
        await row('Dropped').trigger('click');

        history.plays = [viewing];
        absorbUserStates({ 'movie:m1': userState(finished) });
        await flushPromises();
        await button('Drop this title').trigger('click');

        expect(writes()).toEqual([]);
        expect(error).toHaveBeenCalledWith('Your history has changed. Reload the page and check the latest entry.');
    });

    it("takes a film's hold or drop off", async () => {
        await open(movie, { status: 'on_hold' });

        await row('Change status').trigger('click');
        await row('Remove the hold').trigger('click');

        expect(writes()[0]).toMatchObject({ url: '/ui.media.status.update/movie/m1', body: { status: null } });

        await open(mediaSummary({ type: 'movie', ref: 'm2', title: 'Ronin' }), { status: 'dropped' });
        await row('Change status').trigger('click');
        await row('Remove the drop').trigger('click');

        expect(writes()[1]).toMatchObject({ url: '/ui.media.status.update/movie/m2', body: { status: null } });
    });

    it('goes back from the status the title already has', async () => {
        history.plays = [viewing];
        await open(movie, finished);

        await row('Change status').trigger('click');
        await row('Watched').trigger('click');

        expect(row('Change status').exists()).toBe(true);
        expect(writes()).toEqual([]);
    });

    it('resumes a show dropped half way by taking the drop off', async () => {
        await open(show, { status: 'dropped', watchedEpisodes: 3, airedEpisodes: 9, remainingEpisodes: 6 });

        await row('Change status').trigger('click');
        await row('In progress').trigger('click');

        expect(writes()).toEqual([{ url: '/ui.media.status.update/show/s1', method: 'PUT', body: { status: null, amount: null, dropped_at: null } }]);
    });

    it('takes a completion out of the history only once confirmed', async () => {
        history.plays = [playthrough];
        await open(game, { ...finished, playedAmount: playthrough.amount });
        await row('Change status').trigger('click');

        answerConfirm.mockResolvedValueOnce(false);
        await row('In progress').trigger('click');
        await flushPromises();

        expect(answerConfirm).toHaveBeenCalledWith(
            expect.objectContaining({ message: 'The completion leaves your history; the hours played stay with this attempt.' }),
        );
        expect(writes()).toEqual([]);

        await row('In progress').trigger('click');
        await flushPromises();

        expect(writes()).toEqual([
            { url: '/ui.media.status.update/game/g1', method: 'PUT', body: { status: 'in_progress', amount: null, dropped_at: null, play_id: 7 } },
        ]);
    });

    it('edits the hours of the selected playthrough alone when changing it to a drop', async () => {
        history.plays = [playthrough, { ...playthrough, id: 5, amount: 120 }];
        await open(game, { ...finished, plays: 2, playedAmount: 720 });
        await row('Change status').trigger('click');
        await row('Dropped').trigger('click');

        expect(screen().text()).toContain('The completion turns into a drop');
        expect((screen().find('input[type="number"]').element as HTMLInputElement).value).toBe('10');

        await screen().find('input[type="number"]').setValue('1.5');
        await button('Drop this title').trigger('click');

        expect(nth(writes(), 0).body).toEqual({ status: 'dropped', amount: 90, dropped_at: 'now', play_id: 7 });
    });

    it('leaves two minutes intact when the rounded hours were not edited', async () => {
        history.plays = [
            { ...playthrough, amount: 2 },
            { ...playthrough, id: 5 },
        ];
        await open(game, { ...finished, plays: 2, playedAmount: 602 });
        await row('Change status').trigger('click');
        await row('Dropped').trigger('click');
        await button('Drop this title').trigger('click');

        expect(nth(writes(), 0).body).toEqual({ status: 'dropped', amount: null, dropped_at: 'now', play_id: 7 });
    });

    it('keeps the date of the completion a drop replaces, when asked', async () => {
        history.plays = [playthrough];
        await open(game, { ...finished, playedAmount: playthrough.amount });
        await row('Change status').trigger('click');
        await row('Dropped').trigger('click');

        await screen().find('button[aria-label="Change the date"]').trigger('keydown', { key: 'Enter' });
        await flushPromises();
        await screen()
            .findAll('[role=menuitem]')
            .find((item) => item.text() === 'Original date')!
            .trigger('click');
        await flushPromises();

        expect(screen().find('button[aria-label="Change the date"]').text()).toBe('Mar 1');

        await button('Drop this title').trigger('click');

        expect(nth(writes(), 0).body).toEqual({ status: 'dropped', amount: null, dropped_at: '2026-03-01T20:00:00.000Z', play_id: 7 });
    });

    it('offers no original date of a completion without one, and can drop it without a date', async () => {
        history.plays = [{ ...playthrough, watchedAt: null }];
        await open(game, { ...finished, watchedAt: null, playedAmount: playthrough.amount });
        await row('Change status').trigger('click');
        await row('Dropped').trigger('click');
        await pickWhen("I don't remember");

        expect(screen().text()).not.toContain('Original date');

        await button('Drop this title').trigger('click');

        expect(nth(writes(), 0).body).toEqual({ status: 'dropped', amount: null, dropped_at: 'unknown', play_id: 7 });
    });

    it('leaves the original date in its step: another dated step starts from now', async () => {
        history.plays = [playthrough];
        await open(game, { ...finished, playedAmount: playthrough.amount, canStartOver: true });
        await row('Change status').trigger('click');
        await row('Dropped').trigger('click');
        await screen().find('button[aria-label="Change the date"]').trigger('keydown', { key: 'Enter' });
        await flushPromises();
        await screen()
            .findAll('[role=menuitem]')
            .find((item) => item.text() === 'Original date')!
            .trigger('click');
        await flushPromises();

        await back();
        await back();
        await row('Add a playthrough').trigger('click');
        await row('Completed again').trigger('click');
        await button('Add a playthrough').trigger('click');

        expect(writes()).toEqual([
            { url: '/ui.media.attempts.store/game/g1', method: 'POST', body: { status: 'completed', watched_at: 'now', amount: null } },
        ]);
    });

    it('drops an untouched title with the moment it happened', async () => {
        await open(movie);

        await row('Drop').trigger('click');
        await button('Drop this title').trigger('click');

        expect(writes()[0]).toMatchObject({ body: { status: 'dropped', amount: null, dropped_at: 'now' } });
    });

    it('skips an episode at once', async () => {
        await open(mediaSummary({ type: 'episode', ref: 's1:1:2', title: 'Half Loop' }));

        await row('Skip the episode').trigger('click');

        expect(writes()).toEqual([
            { url: '/ui.media.status.update/episode/s1:1:2', method: 'PUT', body: { status: 'dropped', amount: null, dropped_at: null } },
        ]);
    });
});

describe('seasons and episodes', () => {
    const season = mediaSummary({ type: 'season', ref: 's1:2', title: 'Season 2' });
    const episode = mediaSummary({ type: 'episode', ref: 's1:2:3', title: 'Woe' });

    it('watches a whole season in one go, and takes a skip off', async () => {
        await open(season, { airedEpisodes: 8, remainingEpisodes: 8, watchedEpisodes: 0 });
        await row('Watch the whole season').trigger('click');

        await open(mediaSummary({ type: 'season', ref: 's1:3', title: 'Season 3' }), { status: 'dropped', airedEpisodes: 8, remainingEpisodes: 0 });
        await row('Remove the skip').trigger('click');

        expect(writes()).toEqual([
            { url: '/ui.media.plays.store/season/s1:2', method: 'POST', body: { watched_at: 'now', amount: null } },
            { url: '/ui.media.status.update/season/s1:3', method: 'PUT', body: { status: null, amount: null, dropped_at: null } },
        ]);
    });

    it("removes a season's own skip without changing the show's hold", async () => {
        await open(season, { status: 'dropped', rootStatus: 'on_hold', watchedEpisodes: 2, airedEpisodes: 8, remainingEpisodes: 0 });

        expect(row('Watch the whole season').text()).toContain('The skip is removed');
        expect(screen().text()).not.toContain('Go to the show');
        await row('Remove the skip').trigger('click');

        expect(writes()).toEqual([
            { url: '/ui.media.status.update/season/s1:2', method: 'PUT', body: { status: null, amount: null, dropped_at: null } },
        ]);
    });

    it('explains what resumes a show when a season inherits its hold', async () => {
        await open(season, {
            status: 'on_hold',
            rootStatus: 'on_hold',
            statusInherited: true,
            watchedEpisodes: 2,
            airedEpisodes: 8,
            remainingEpisodes: 6,
        });

        expect(row('Watch the remaining 6 episodes').text()).toContain('Resumes the show');
        expect(row('Go to the show').text()).toContain('The show’s status changes there');
        expect(row('Go to the show').attributes('href')).toBe('/show.details/s1');
        expect(buttonTexts(screen()).some((label) => label.startsWith('Change status'))).toBe(false);
    });

    it('watches an episode again on the day picked', async () => {
        await open(episode, { watched: true, plays: 1 });

        await row('Watch again').trigger('click');
        await button('Mark as watched').trigger('click');

        expect(writes()).toEqual([{ url: '/ui.media.plays.store/episode/s1:2:3', method: 'POST', body: { watched_at: 'now', amount: null } }]);
    });
});

describe('adding an attempt', () => {
    it('opens a new one beside a dropped game at once, and closes', async () => {
        await open(game, { status: 'dropped', latestDropped: true, droppedAmount: 120, canStartOver: true });

        await row('Add a playthrough').trigger('click');
        await row('Playing again').trigger('click');

        expect(writes()).toEqual([
            { url: '/ui.media.attempts.store/game/g1', method: 'POST', body: { status: 'in_progress', watched_at: 'now', amount: null } },
        ]);
        expect(useMediaModals().modals.watched).toBeNull();
    });

    it('adds a finished one with its date and its hours', async () => {
        await open(game, { watched: true, plays: 1, canStartOver: true });

        await row('Add a playthrough').trigger('click');
        await row('Completed again').trigger('click');
        await screen().find('input[type="number"]').setValue('12');
        await button('Add a playthrough').trigger('click');

        expect(writes()).toEqual([
            { url: '/ui.media.attempts.store/game/g1', method: 'POST', body: { status: 'completed', watched_at: 'now', amount: 720 } },
        ]);
    });

    it('adds a finished one without its hours, as they are optional', async () => {
        await open(game, { watched: true, plays: 1, canStartOver: true });

        await row('Add a playthrough').trigger('click');
        await row('Completed again').trigger('click');
        await button('Add a playthrough').trigger('click');

        expect(writes()).toEqual([
            { url: '/ui.media.attempts.store/game/g1', method: 'POST', body: { status: 'completed', watched_at: 'now', amount: null } },
        ]);
    });

    it('pauses a rewatch beside a watched film at once', async () => {
        await open(movie, { watched: true, plays: 1, canStartOver: true });

        await row('Add a viewing').trigger('click');
        await row('Rewatch on hold').trigger('click');

        expect(writes()).toEqual([
            { url: '/ui.media.attempts.store/movie/m1', method: 'POST', body: { status: 'on_hold', watched_at: 'now', amount: null } },
        ]);
    });

    it('watches a dropped film again beside its drop', async () => {
        await open(movie, { status: 'dropped', latestDropped: true, canStartOver: true });

        await row('Add a viewing').trigger('click');
        await row('Watched again').trigger('click');
        await button('Add a viewing').trigger('click');

        expect(nth(writes(), 0)).toMatchObject({
            url: '/ui.media.attempts.store/movie/m1',
            body: { status: 'completed', watched_at: 'now', amount: null },
        });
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
        await open(show, { inProgress: true, watchedEpisodes: 4, airedEpisodes: 9, remainingEpisodes: 5, plays: 13, cycle: 2 });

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

describe('comic issues', () => {
    it('offers the first issue and the full series with the same icons as a show', async () => {
        await open(mediaSummary({ type: 'comic', ref: '42', progressTotal: 716 }), { airedEpisodes: 716 });
        expect(row('Read all 716 issues').find('svg').exists()).toBe(true);
        expect(screen().text()).not.toContain('Read the next issue');
        await pickWhen('Release date');
        await button('Read the first issue').trigger('click');
        expect(writes()[0]?.body).toMatchObject({ watched_at: 'release', next_issue: true });
    });

    it('offers the whole comic without guessing the number already released from the catalog total', async () => {
        await open(mediaSummary({ type: 'comic', ref: '42', progressTotal: 716 }));
        expect(screen().text()).not.toContain('716 issues');
        await row('Read the whole comic').trigger('click');
        expect(writes()[0]?.body).toMatchObject({ watched_at: 'now', all_issues: true });
    });

    it('marks the next issue without a manual counter or percent field', async () => {
        await open(mediaSummary({ type: 'comic', ref: '42', progressTotal: 716 }), {
            watchedEpisodes: 1,
            airedEpisodes: 716,
            remainingEpisodes: 715,
            nextEpisode: episodePointer({ type: 'issue', ref: '42:99', seasonNumber: null, number: 2, issueNumber: '1A' }),
        });
        expect(screen().find('input[type="number"]').exists()).toBe(false);
        expect(screen().text()).not.toContain('Percent');
        expect(row('Read the remaining 715 issues').exists()).toBe(true);
        await button('Read #1A').trigger('click');
        await flushPromises();
        expect(writes()).toEqual([{ url: '/ui.media.plays.store/comic/42', method: 'POST', body: { watched_at: 'now', next_issue: true } }]);
    });
});

it('uses reading actions on the issue and keeps legacy reads without a fake history', async () => {
    const issue = mediaSummary({ type: 'issue', ref: '42:99' });
    await open(issue);
    expect(row('Skip the issue').exists()).toBe(true);
    expect(button('Mark as read').exists()).toBe(true);
    await open(issue, { watched: true, plays: 0 });
    expect(screen().text()).toContain('Read again');
    expect(screen().text()).toContain('Mark as unread');
    await open(issue, { watched: true, plays: 2 });
    expect(screen().text()).toContain('Mark as unread');
});

describe('comic status writes', () => {
    const comic = mediaSummary({ type: 'comic', ref: '42', progressTotal: 716 });
    const issue = mediaSummary({ type: 'issue', ref: '42:99', number: 501, extra: { issueNumber: '500' }, releaseDate: '1993-08-19' });
    const started = {
        watchedEpisodes: 3,
        skippedEpisodes: 5,
        remainingEpisodes: 708,
        airedEpisodes: 716,
        nextEpisode: episodePointer({ type: 'issue', ref: '42:98', seasonNumber: null, number: 1, issueNumber: '0' }),
    };

    it('can skip an issue and remove the skip without starting a reading', async () => {
        vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] });
        await open(issue);
        await row('Skip the issue').trigger('click');
        await vi.advanceTimersByTimeAsync(500);

        await open(issue, { status: 'dropped' });
        expect(button('Mark as read').exists()).toBe(true);
        await row('Remove the skip').trigger('click');
        await flushPromises();

        expect(writes()).toEqual(
            ['dropped', null].map((status) => ({
                url: '/ui.media.status.update/issue/42:99',
                method: 'PUT',
                body: { status, amount: null, dropped_at: null },
            })),
        );
    });

    it('can date a reading of a skipped issue to its own release', async () => {
        await open(issue, { status: 'dropped' });
        await pickWhen('Release date');
        await button('Mark as read').trigger('click');
        expect(writes()).toEqual([
            { url: '/ui.media.plays.store/issue/42:99', method: 'POST', body: { watched_at: 'release', ask_earlier: true, amount: null } },
        ]);
    });

    it('adds a repeat in the same cycle and never offers to skip a read issue', async () => {
        await open(issue, { watched: true, plays: 1, cycle: 2 });
        expect(screen().text()).not.toContain('Skip');
        await row('Read again').trigger('click');
        await button('Mark as read').trigger('click');
        expect(writes()[0]).toMatchObject({ url: '/ui.media.plays.store/issue/42:99', body: { watched_at: 'now' } });
    });

    it('can remove one reading separately from all readings', async () => {
        history.plays = [2, 1].map((id) => ({ id, watchedAt: '2026-09-10T12:00:00Z', outcome: 'completed', amount: null, cycle: 1 }));
        await open(issue, { watched: true, plays: 2 });
        expect(row('History').text()).toContain('2 entries');
        await row('History').trigger('click');
        await screen().get('button[aria-label="Remove this entry"]').trigger('click');
        await flushPromises();
        expect(writes()[0]).toMatchObject({ url: '/ui.plays.destroy/2', method: 'DELETE' });
        expect(reads('plays.index')).toHaveLength(2);
        await row('Mark as unread').trigger('click');
        await flushPromises();
        expect(writes()[1]).toMatchObject({ url: '/ui.media.plays.destroy/issue/42:99', method: 'DELETE', body: { cycle: 1 } });
    });

    it('marks only remaining issues at their release dates, without relying on the series date', async () => {
        await open(comic, started);
        expect(button('Read #0').exists()).toBe(true);
        expect(row('Read the remaining 708 issues').text()).toContain('With the same date');
        await pickWhen('Release date');
        expect(row('Read the remaining 708 issues').text()).toContain('Each on its release date');
        await row('Read the remaining 708 issues').trigger('click');
        expect(writes()[0]?.body).toEqual({ watched_at: 'release', all_issues: true });
    });

    it('updates the date explanation when resuming a paused reading', async () => {
        await open(comic, { ...started, status: 'on_hold' });
        const action = () => row('Read the remaining 708 issues').text();
        expect(action()).toContain('Resumes, with the same date');
        await pickWhen('Release date');
        expect(action()).toContain('Resumes, using each release date');
        await pickWhen('Now');
        expect(action()).toContain('Resumes, with the same date');
    });

    it.each(['issue', 'episode'])('keeps the active cycle on a confirmed deletion of one %s', async (type) => {
        await open(mediaSummary({ type, ref: '42:99' }), { watched: true, cycle: 3, cycleId: 37, plays: 4 });
        await row(type === 'issue' ? 'Mark as unread' : 'Mark as unwatched').trigger('click');
        await flushPromises();
        expect(writes()).toEqual([{ url: '/ui.media.plays.destroy/' + type + '/42:99', method: 'DELETE', body: { cycle: 3, cycle_id: 37 } }]);
    });

    it('sends nothing if the active cycle changes while confirmation is open', async () => {
        await open(comic, { ...started, cycle: 2 });
        answerConfirm.mockImplementationOnce(async () => {
            absorbUserStates({ 'comic:42': userState({ ...started, cycle: 1 }) });
            return true;
        });
        await row('Mark as unread').trigger('click');
        await flushPromises();
        expect(writes()).toHaveLength(0);
    });

    it.each(['dropped', 'on_hold'] as const)('resumes a series from %s by clearing the status', async (status) => {
        await open(comic, { ...started, status });
        await row('Change status').trigger('click');
        await row('In progress').trigger('click');
        expect(writes()[0]).toMatchObject({
            url: '/ui.media.status.update/comic/42',
            method: 'PUT',
            body: { status: null, amount: null, dropped_at: null },
        });
    });

    it('takes a hold and a dated drop on the series, without an amount', async () => {
        vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] });
        await open(comic);
        await row('Put on hold').trigger('click');
        await vi.advanceTimersByTimeAsync(500);
        expect(writes()[0]?.body).toEqual({ status: 'on_hold', amount: null, dropped_at: null });

        await open(comic, { ...started, status: 'on_hold' });
        await row('Change status').trigger('click');
        await row('Dropped').trigger('click');
        expect(screen().find('input[type="number"]').exists()).toBe(false);
        await button('Drop this title').trigger('click');
        await flushPromises();
        expect(writes()[1]?.body).toEqual({ status: 'dropped', amount: null, dropped_at: 'now' });
    });

    it('confirms clearing the active cycle, including skips', async () => {
        await open(comic, { ...started, cycle: 2, cycleId: 27 });
        expect(screen().text()).not.toContain('Remove progress');
        answerConfirm.mockResolvedValueOnce(false);
        await row('Mark as unread').trigger('click');
        await flushPromises();
        expect(answerConfirm).toHaveBeenCalledWith(
            expect.objectContaining({ message: 'This removes all readings and skips for 8 issues in this cycle. Earlier cycles stay.' }),
        );
        expect(writes()).toEqual([]);
        await row('Mark as unread').trigger('click');
        await flushPromises();
        expect(writes()).toEqual([{ url: '/ui.media.plays.destroy/comic/42', method: 'DELETE', body: { cycle: 2, cycle_id: 27 } }]);
    });

    it('starts a new reading cycle beside the history', async () => {
        await open(comic, { ...started, status: 'dropped', canStartOver: true });
        await row('Read from the start').trigger('click');
        expect(writes()).toEqual([{ url: '/ui.media.attempts.store/comic/42', method: 'POST', body: {} }]);
    });

    it('keeps the cancellation bound to the displayed cycle, including every reading and skip', async () => {
        const cycle = { startedAt: null, airedEpisodes: 716, firstPlayAt: null, lastPlayAt: null };
        history.cycles = [
            { ...cycle, number: 2, cycleId: 41, watchedEpisodes: 3, completed: false, plays: 9, isActive: true, canCancel: true },
            { ...cycle, number: 1, watchedEpisodes: 716, completed: true, plays: 718, isActive: false, canCancel: false },
        ];
        await open(comic, { ...started, cycle: 2, cycleId: 41 });
        await row('Reading cycles').trigger('click');
        expect(screen().text()).toContain('Read 3 of 716 issues');
        expect(screen().text()).toContain('Read 716 of 716 issues');
        await row('Undo the reset').trigger('click');
        await flushPromises();
        expect(answerConfirm).toHaveBeenCalledWith(
            expect.objectContaining({ message: 'This deletes 9 entries from this cycle. The previous cycle stays untouched.' }),
        );
        expect(writes()).toEqual([{ url: '/ui.media.cycles.destroy/comic/42', method: 'DELETE', body: { cycle: 2, cycle_id: 41 } }]);
    });
});

describe.each(['show', 'comic'])('a replacement cycle with the same number on a %s', (type) => {
    const media = mediaSummary({ type, ref: '42' });
    const state = { cycle: 2, cycleId: 57, watchedEpisodes: 3, airedEpisodes: 9, plays: 12 };
    const cyclesLabel = type === 'show' ? 'Watch cycles' : 'Reading cycles';
    const clearLabel = type === 'show' ? 'Mark as unwatched' : 'Mark as unread';
    const cycle = { startedAt: null, firstPlayAt: null, lastPlayAt: null, airedEpisodes: 9 };
    const list = (cycleId: number): WatchCycleSummary[] => [
        { ...cycle, number: 2, cycleId, watchedEpisodes: 3, plays: 3, completed: false, isActive: true, canCancel: true },
        { ...cycle, number: 1, watchedEpisodes: 9, plays: 9, completed: true, isActive: false, canCancel: false },
    ];

    it.each(['clear', 'undo'])('refuses to %s if a reset is undone and restarted during confirmation', async (operation) => {
        history.cycles = list(57);
        await open(media, state);
        if (operation === 'undo') await row(cyclesLabel).trigger('click');
        answerConfirm.mockImplementationOnce(async () => {
            absorbUserStates({ [type + ':42']: userState({ cycle: 1 }) });
            history.cycles = list(58);
            absorbUserStates({ [type + ':42']: userState({ ...state, cycleId: 58 }) });
            return true;
        });
        await row(operation === 'undo' ? 'Undo the reset' : clearLabel).trigger('click');
        await flushPromises();
        expect(writes()).toHaveLength(0);
        expect(row(cyclesLabel).exists()).toBe(true);
    });

    it('does not retarget an older history row to the active cycle', async () => {
        history.cycles = list(56);
        await open(media, state);
        await row(cyclesLabel).trigger('click');
        await flushPromises();
        expect(screen().text()).not.toContain('Undo the reset');
        expect(writes()).toHaveLength(0);
    });
});

it.each(['issue', 'episode'])('keeps a future %s release unavailable without blocking a reading today', async (type) => {
    await open(mediaSummary({ type, ref: '42:99', releaseDate: '2030-01-01' }));
    await screen().get('button[aria-label="Change the date"]').trigger('keydown', { key: 'Enter' });
    await flushPromises();
    const menu = screen().findAll('[role=menuitem]');
    expect(menu.find((item) => item.text() === 'Release date')?.attributes('aria-disabled')).toBe('true');
    expect(menu.find((item) => item.text() === 'Now')?.attributes('aria-disabled')).not.toBe('true');
    await menu.find((item) => item.text() === 'Specific date')!.trigger('click');
    await flushPromises();
    await screen().get('input[type="datetime-local"]').setValue('2030-01-01T10:00');
    expect(button(type === 'issue' ? 'Mark as read' : 'Mark as watched').attributes('disabled')).toBeDefined();
    expect(writes()).toHaveLength(0);
});

it('does not stamp the series launch on a later reading and blocks a future manual date on both actions', async () => {
    await open(mediaSummary({ type: 'comic', ref: '42', releaseDate: '1940-01-01', progressTotal: 716 }), { airedEpisodes: 716 });
    await pickWhen('Release date');
    expect(screen().get('button[aria-label="Change the date"]').text()).toBe('Release date');
    await pickWhen('Specific date');
    await screen().get('input[type="datetime-local"]').setValue('2030-01-01T10:00');
    expect(button('Read the first issue').attributes('disabled')).toBeDefined();
    expect(row('Read all 716 issues').attributes('disabled')).toBeDefined();
    expect(writes()).toHaveLength(0);
});

it.each(['show', 'comic'])('offers only a hold or drop when every part of a %s is still ahead', async (type) => {
    await open(mediaSummary({ type, ref: '42', progressTotal: 6 }), {
        watchedEpisodes: 0,
        airedEpisodes: 0,
        remainingEpisodes: 0,
        nextEpisode: null,
    });
    expect(screen().text()).not.toContain('Read the first issue');
    expect(screen().text()).not.toContain('Read the whole comic');
    expect(screen().text()).not.toContain('Read all');
    expect(screen().text()).not.toContain('Watch the whole show');
    expect(screen().find('button[aria-label="Change the date"]').exists()).toBe(false);
    expect(row('Put on hold').exists()).toBe(true);
    expect(row('Drop').exists()).toBe(true);
    expect(writes()).toHaveLength(0);
});

describe('the episodes before one', () => {
    const episode = mediaSummary({ type: 'episode', ref: '1:3:5', title: 'Five', number: 5, releaseDate: '2020-03-05', extra: { seasonNumber: 3 } });
    const run = {
        count: 27,
        first: episodePointer({ ref: '1:1:1', seasonNumber: 1, number: 1 }),
        last: episodePointer({ ref: '1:3:4', seasonNumber: 3, number: 4 }),
    };
    const offer = () => screen().find('[role="checkbox"]');

    it('are offered by their count and range, and left alone unless asked for', async () => {
        history.earlier = run;
        await open(episode);

        expect(offer().attributes('aria-checked')).toBe('false');
        expect(offer().element.closest('label')?.textContent?.trim()).toBe('Also mark 27 earlier episodes (S01E01–S03E04)');

        await button('Mark as watched').trigger('click');

        expect(nth(writes(), 0).body).toEqual({ watched_at: 'now', amount: null });
    });

    it('are marked along with it under the date picked for it', async () => {
        history.earlier = run;
        await open(episode);

        await offer().trigger('click');
        await pickWhen('Release date');
        await button('Mark as watched').trigger('click');

        expect(writes()).toEqual([
            { url: '/ui.media.plays.store/episode/1:3:5', method: 'POST', body: { watched_at: 'release', amount: null, mark_earlier: true } },
        ]);
    });

    it('name a single one by its code alone', async () => {
        history.earlier = { count: 1, first: run.last, last: run.last };
        await open(episode);

        expect(offer().element.closest('label')?.textContent?.trim()).toBe('Also mark the earlier episode (S03E04)');
    });

    it('are not asked about where there is no episode to mark', async () => {
        history.earlier = run;
        await open(episode, { watched: true, plays: 1 });
        expect(offer().exists()).toBe(false);

        useMediaModals().close();
        await open(movie);
        expect(offer().exists()).toBe(false);

        useMediaModals().close();
        await open(mediaSummary({ type: 'issue', ref: 'i9', number: 9 }));
        expect(offer().exists()).toBe(false);
        expect(reads('plays.earlier')).toEqual([]);
    });
});
