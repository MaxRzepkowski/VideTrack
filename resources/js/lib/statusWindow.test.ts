import {
    attemptChoices,
    choiceStatus,
    cycleSnapshot,
    dropAmount,
    fieldAmount,
    primaryAction,
    recordedMoment,
    removesCompletion,
    sameCycle,
    stepOf,
    visibleCompletion,
    type Primary,
} from '@/lib/statusWindow';
import { attemptItems, choiceItems, ROW_LOOK, rowItems, stepTitle } from '@/lib/statusWindowItems';
import { completionRemovalWarning } from '@/lib/statusWindowText';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import type { EpisodePointer, UserMediaState } from '@/types/generated';
import type { MediaSummary, PlayEntry } from '@/types/media';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

it('distinguishes a new cycle with the same number and preserves the implicit first one', () => {
    const second = cycleSnapshot(userState({ cycle: 2, cycleId: 9 }));
    expect(sameCycle(second, userState({ cycle: 2, cycleId: 9 }))).toBe(true);
    expect(sameCycle(second, userState({ cycle: 2, cycleId: 11 }))).toBe(false);
    expect(sameCycle(second, null)).toBe(false);
    expect(sameCycle(cycleSnapshot(userState()), userState())).toBe(true);
});

const movie = mediaSummary({ type: 'movie' });
const game = mediaSummary({ type: 'game' });
const book = mediaSummary({ type: 'book', progressTotal: 400 });
const show = mediaSummary({ type: 'show', ref: 's1' });
const season = mediaSummary({ type: 'season', ref: 's1:2' });
const episode = mediaSummary({ type: 'episode', ref: 's1:2:3' });
const completion: PlayEntry = { id: 8, cycle: 1, watchedAt: '2026-03-01T20:00:00+00:00', outcome: 'completed', amount: 600, source: null };

const pointer = (number: number): EpisodePointer => ({ type: 'episode', ref: `s1:1:${number}`, title: 'Woe', number, seasonNumber: 1 });

const midway = { watchedEpisodes: 3, airedEpisodes: 10, remainingEpisodes: 7, nextEpisode: pointer(4) };
const finished = { watched: true, watchedEpisodes: 10, airedEpisodes: 10, remainingEpisodes: 0, plays: 10 };

const labels = (media: MediaSummary, state: Partial<UserMediaState>, cycles = false): string[] =>
    rowItems(media, userState(state), { history: false, cycles }, { count: 0, last: null }).map((row) => row.label);

describe('the window of each state', () => {
    it.each<[string, MediaSummary, Partial<UserMediaState>, Primary | null, string[]]>([
        ['a film untouched', movie, {}, 'mark', ['Put on hold', 'Drop']],
        ['a film on hold', movie, { status: 'on_hold' }, null, ['Change status']],
        ['a film dropped', movie, { status: 'dropped', latestDropped: true, canStartOver: true }, null, ['Change status', 'Add a viewing']],
        ['a film watched', movie, { watched: true, plays: 1, canStartOver: true }, null, ['Change status', 'Add a viewing']],
        ['a game untouched', game, {}, 'session', ['Mark as completed', 'Put on hold', 'Drop']],
        ['a game in progress', game, { status: 'in_progress', progress: 120 }, 'session', ['Change status', 'Correct the total', 'Remove progress']],
        ['a game on hold', game, { status: 'on_hold', progress: 120 }, 'session', ['Change status', 'Correct the total']],
        [
            'a game dropped',
            game,
            { status: 'dropped', latestDropped: true, droppedAmount: 120, canStartOver: true },
            'session',
            ['Change status', 'Add a playthrough'],
        ],
        ['a game completed', game, { watched: true, plays: 1, canStartOver: true }, null, ['Change status', 'Add a playthrough']],
        ['a book being read', book, { status: 'in_progress', progress: 120 }, 'session', ['Change status', 'Remove progress']],
        ['a show untouched', show, {}, 'nextEpisode', ['Watch the whole show', 'Put on hold', 'Drop']],
        ['a show under way', show, midway, 'nextEpisode', ['Watch the remaining 7 episodes', 'Change status', 'Mark as unwatched']],
        [
            'a show dropped half way',
            show,
            { ...midway, status: 'dropped', canStartOver: true },
            'nextEpisode',
            ['Watch the remaining 7 episodes', 'Change status', 'Watch from the start', 'Mark as unwatched'],
        ],
        ['a show watched', show, { ...finished, canStartOver: true }, null, ['Change status', 'Watch from the start', 'Mark as unwatched']],
        ['a season untouched', season, {}, 'nextEpisode', ['Watch the whole season', 'Skip the season']],
        ['a season under way', season, midway, 'nextEpisode', ['Watch the remaining 7 episodes', 'Skip the rest of the season', 'Mark as unwatched']],
        ['a season watched', season, finished, null, ['Mark as unwatched']],
        [
            'a season skipped',
            season,
            { status: 'dropped', airedEpisodes: 8, remainingEpisodes: 0 },
            null,
            ['Watch the whole season', 'Remove the skip'],
        ],
        [
            'a season dropped with its show',
            season,
            { ...midway, status: 'dropped', rootStatus: 'dropped', statusInherited: true },
            'nextEpisode',
            ['Watch the remaining 7 episodes', 'Go to the show', 'Mark as unwatched'],
        ],
        ['an episode unwatched', episode, {}, 'mark', ['Skip the episode']],
        ['an episode watched', episode, { watched: true, plays: 1 }, null, ['Watch again', 'Mark as unwatched']],
        ['an episode skipped', episode, { status: 'dropped', latestDropped: true }, 'mark', ['Remove the skip']],
    ])('%s', (_, media, state, primary, rows) => {
        expect(primaryAction(media, userState(state))).toBe(primary);
        expect(labels(media, state)).toEqual(rows);
    });

    it('says what the rows of a show, a season and an episode do to the watching', () => {
        const said = (media: MediaSummary, state: Partial<UserMediaState>) =>
            rowItems(media, userState(state), { history: false, cycles: false }, { count: 0, last: null }).map((row) => row.description);

        expect(said(show, {})).toEqual(['With the same date', 'Set aside for later', 'You stop watching it']);
        expect(said(show, { ...midway, status: 'dropped', canStartOver: true })).toEqual([
            'Resumes, with the same date',
            '',
            'A new cycle from the first episode',
            '3 episodes become unwatched',
        ]);
        expect(said(season, midway)).toEqual(['With the same date', 'You move on to the next season', '3 episodes become unwatched']);
        expect(said(season, { status: 'dropped', airedEpisodes: 8 })).toEqual(['The skip is removed', 'Its episodes are to watch again']);
        expect(said(episode, {})).toEqual(['You move on to the next episode']);
        expect(said(episode, { watched: true, plays: 1 })).toEqual(['Another viewing, the progress stays as it is', 'The episode becomes unwatched']);
    });

    it('says a whole run nobody dates is kept without a date', () => {
        const said = (state: Partial<UserMediaState>) =>
            rowItems(show, userState(state), { history: false, cycles: false }, { count: 0, last: null }, 'unknown')[0]?.description;

        expect(said({})).toBe('Without a date');
        expect(said({ ...midway, status: 'dropped', canStartOver: true })).toBe('Resumes, without a date');
    });

    it('sums the history up by its last entry, and by its count alone when no entry has a date', () => {
        const summary = (media: MediaSummary, count: number, last: string | null) =>
            rowItems(media, userState({ watched: true, plays: count }), { history: true, cycles: false }, { count, last }).at(-1)?.description;

        expect(summary(movie, 2, '2026-10-01T20:00:00Z')).toBe('2 plays, last on Oct 1, 2026, 8:00 PM');
        expect(summary(movie, 2, null)).toBe('2 plays');
        expect(summary(mediaSummary({ type: 'issue' }), 1, null)).toBe('1 reading');
    });

    it('lists the cycles of a show started over, and its history once there is one', () => {
        expect(labels(show, { cycle: 2, inProgress: true, watchedEpisodes: 0, airedEpisodes: 10, nextEpisode: pointer(1) }, true)).toEqual([
            'Watch all 10 episodes',
            'Change status',
            'Watch cycles',
        ]);
        expect(
            rowItems(movie, userState({ watched: true, plays: 1 }), { history: true, cycles: false }, { count: 1, last: null }).at(-1),
        ).toMatchObject({
            id: 'history',
            leads: 'unfold',
        });
    });

    it('colours "Change status" with the status the title has now, its glyph its own', () => {
        const change = (media: MediaSummary, state: Partial<UserMediaState>) =>
            rowItems(media, userState(state), { history: false, cycles: false }, { count: 0, last: null }).find((row) => row.id === 'change')?.look
                .tone;

        expect(change(movie, { status: 'on_hold' })).toBe('hold');
        expect(change(game, { status: 'dropped' })).toBe('drop');
        expect(change(game, { watched: true })).toBe('watched');
        expect(change(show, midway)).toBe('progress');
        expect(rowItems(movie, userState({ status: 'on_hold' }), { history: false, cycles: false }, { count: 0, last: null })[0]?.look.icon).toBe(
            ROW_LOOK.change.icon,
        );
        expect(stepTitle({ name: 'change' }, movie, userState({ status: 'on_hold' }))?.color).toBe('var(--color-status-onhold)');
    });

    it("leads a season with its show's status to the show's page", () => {
        const toShow = rowItems(
            season,
            userState({ ...midway, status: 'on_hold', statusInherited: true }),
            { history: false, cycles: false },
            { count: 0, last: null },
        ).find((row) => row.id === 'toShow');

        expect(toShow?.href).toBe('/show.details/s1');
    });
});

describe('changing the status', () => {
    const listed = (media: MediaSummary, state: Partial<UserMediaState>): string[] =>
        choiceItems(media, userState(state)).map((choice) => (choice.current ? `${choice.label}*` : choice.label));

    it.each<[string, MediaSummary, Partial<UserMediaState>, string[]]>([
        ['a film on hold', movie, { status: 'on_hold' }, ['Watched', 'On hold*', 'Dropped', 'Remove the hold']],
        ['a film dropped', movie, { status: 'dropped' }, ['Watched', 'On hold', 'Dropped*', 'Remove the drop']],
        ['a film watched', movie, { watched: true }, ['Watched*', 'On hold', 'Dropped']],
        ['a game in progress', game, { status: 'in_progress' }, ['In progress*', 'Completed', 'On hold', 'Dropped']],
        ['a game completed', game, { watched: true }, ['In progress', 'Completed*', 'On hold', 'Dropped']],
        ['a show under way', show, midway, ['In progress*', 'On hold', 'Dropped']],
        ['a show on hold', show, { ...midway, status: 'on_hold' }, ['In progress', 'On hold*', 'Dropped']],
        ['a show dropped half way', show, { ...midway, status: 'dropped' }, ['In progress', 'On hold', 'Dropped*']],
        ['a show dropped untouched', show, { status: 'dropped', watchedEpisodes: 0 }, ['On hold', 'Dropped*', 'Remove the drop']],
        ['a show watched', show, finished, ['On hold', 'Dropped']],
        ['a season', season, midway, []],
    ])('offers %s what it can reach', (_, media, state, choices) => {
        expect(listed(media, state)).toEqual(choices);
    });

    it('says what each status does from where the title stands', () => {
        const said = (media: MediaSummary, state: Partial<UserMediaState>, label: string) =>
            choiceItems(media, userState(state)).find((choice) => choice.label === label)?.description;

        expect(said(game, { watched: true }, 'In progress')).toBe('The completion leaves the history, the progress stays');
        expect(said(game, { watched: true }, 'Dropped')).toBe('The completion turns into a drop');
        expect(said(movie, { status: 'dropped' }, 'Watched')).toBe('The drop turns into a completion');
        expect(said(movie, { status: 'dropped' }, 'On hold')).toBe('The drop leaves the history');
        expect(said(show, { ...midway, status: 'dropped' }, 'In progress')).toBe('Resumes');
        expect(said(show, finished, 'Dropped')).toBe('You stop watching it');
        expect(said(show, finished, 'On hold')).toBe('Set aside for later');
        expect(said(show, { status: 'dropped', watchedEpisodes: 0 }, 'Remove the drop')).toBe('Back to no status');
        expect(said(game, { status: 'in_progress' }, 'In progress')).toBe('Current status');
        expect(said(game, { status: 'in_progress' }, 'On hold')).toBe('The progress stays');
        expect(said(movie, { status: 'dropped' }, 'On hold')).toBe('The drop leaves the history');
        expect(rowItems(movie, userState(), { history: false, cycles: false }, { count: 0, last: null })[0]?.description).toBe('Set aside for later');
        expect(said(movie, { watched: true }, 'On hold')).toBe('The completion leaves the history');
        expect(said(movie, { status: 'dropped' }, 'Remove the drop')).toBe('The drop leaves the history');
    });

    it('asks first only where the completion leaves the history', () => {
        expect(removesCompletion(game, userState({ watched: true }), 'progress')).toBe(true);
        expect(removesCompletion(movie, userState({ watched: true }), 'hold')).toBe(true);
        expect(removesCompletion(game, userState({ watched: true }), 'drop')).toBe(false);
        expect(removesCompletion(show, userState(finished), 'hold')).toBe(false);
        expect(removesCompletion(game, userState({ status: 'on_hold' }), 'progress')).toBe(false);
    });
});

describe('what a choice writes', () => {
    it('sends the status a choice stands for, a show resuming by taking its status off', () => {
        expect(choiceStatus(game, 'progress')).toBe('in_progress');
        expect(choiceStatus(show, 'progress')).toBeNull();
        expect(choiceStatus(movie, 'hold')).toBe('on_hold');
        expect(choiceStatus(movie, 'clear')).toBeNull();
    });

    it('opens a step for finishing and dropping only', () => {
        expect([stepOf('done'), stepOf('completed'), stepOf('drop'), stepOf('dropped'), stepOf('hold'), stepOf('in_progress')]).toEqual([
            'complete',
            'complete',
            'drop',
            'drop',
            null,
            null,
        ]);
    });
});

describe('taking a completion out', () => {
    it('says what goes and what stays, per kind of title', () => {
        expect(completionRemovalWarning(movie)).toBe('The viewing leaves your history and statistics.');
        expect(completionRemovalWarning(game)).toBe('The completion leaves your history; the hours played stay with this attempt.');
        expect(completionRemovalWarning(book)).toBe('The completion leaves your history; the progress stays with this attempt.');
    });
});

describe('adding an attempt', () => {
    it('offers every status the type knows, and beside an open attempt only a closed one', () => {
        expect(attemptChoices(movie, userState({ watched: true }))).toEqual(['completed', 'on_hold', 'dropped']);
        expect(attemptChoices(game, userState({ watched: true }))).toEqual(['in_progress', 'completed', 'on_hold', 'dropped']);
        expect(attemptChoices(game, userState({ watched: true, status: 'in_progress' }))).toEqual(['completed', 'dropped']);
        expect(attemptChoices(movie, userState({ watched: true, status: 'on_hold' }))).toEqual(['completed', 'dropped']);
    });

    it("names each in the type's words, a closed one taking a date first", () => {
        expect(attemptItems(game, userState({ watched: true })).map((item) => [item.label, item.leads ?? null])).toEqual([
            ['Playing again', null],
            ['Completed again', 'step'],
            ['New playthrough on hold', null],
            ['New playthrough dropped', 'step'],
        ]);
        expect(attemptItems(book, userState({ watched: true }))[1]?.label).toBe('Read again');
        expect(attemptItems(movie, userState({ watched: true }))[2]?.label).toBe('Rewatch dropped');
    });
});

describe('the completion shown in the status window', () => {
    const finished = userState({ watched: true, plays: 1, watchedAt: completion.watchedAt, playedAmount: completion.amount });

    it('uses the first entry in the active cycle, respecting the server order for a tie', () => {
        const earlier = { ...completion, id: 2, amount: 110 };
        const otherCycle = { ...completion, cycle: 2, amount: 80, id: 9 };

        expect(visibleCompletion({ ...finished, plays: 3, playedAmount: 790 }, [otherCycle, completion, earlier])).toEqual(completion);
    });

    it('refuses a history that no longer agrees with the card', () => {
        expect(visibleCompletion(finished, [])).toBeNull();
        expect(visibleCompletion(finished, [{ ...completion, id: 0 }])).toBeNull();
        expect(visibleCompletion(finished, [{ ...completion, cycle: 2 }])).toBeNull();
        expect(visibleCompletion(finished, [{ ...completion, amount: 750 }])).toBeNull();
        expect(visibleCompletion(finished, [{ ...completion, watchedAt: '2026-04-01T20:00:00Z' }])).toBeNull();
        expect(visibleCompletion(finished, [completion, { ...completion, id: 3, amount: null }])).toBeNull();
        expect(visibleCompletion(finished, [{ ...completion, id: 9, outcome: 'dropped', amount: null }, completion])).toBeNull();
    });

    it('recognises a completion without a date as the one on the card, and no dated one in its place', () => {
        const undated = { ...completion, watchedAt: null };

        expect(visibleCompletion({ ...finished, watchedAt: null }, [undated])).toEqual(undated);
        expect(visibleCompletion({ ...finished, watchedAt: null }, [completion])).toBeNull();
        expect(visibleCompletion(finished, [undated])).toBeNull();
    });

    it('leaves exact minutes and older page counts on the entry unless edited', () => {
        expect(dropAmount(game, '0', { ...completion, amount: 2 })).toBeNull();
        expect(dropAmount(game, 1.5, { ...completion, amount: 2 })).toBe(90);
        expect(dropAmount(book, '600', completion)).toBeNull();
        expect(dropAmount(book, 125, completion)).toBe(125);
    });
});

describe('the date of the entry a step turns into another', () => {
    it('offers the completion a drop replaces, and the drop a completion replaces', () => {
        const drop = { name: 'drop' as const, newAttempt: false, note: '', completion };
        const complete = { name: 'complete' as const, newAttempt: false, note: '' };
        const watched = userState({ watched: true, plays: 2, watchedAt: '2026-05-01T20:00:00+00:00' });
        const dropped = userState({ status: 'dropped', latestDropped: true, droppedAt: '2026-04-01T20:00:00+00:00' });

        expect(recordedMoment(drop, game, watched)).toBe('2026-03-01T20:00:00+00:00');
        expect(recordedMoment(complete, movie, dropped)).toBe('2026-04-01T20:00:00+00:00');
    });

    it('offers nothing where a new entry is written', () => {
        const watched = userState({ watched: true, plays: 1, watchedAt: '2026-03-01T20:00:00+00:00' });

        expect(recordedMoment({ name: 'drop', newAttempt: true, note: '' }, game, watched)).toBeNull();
        expect(recordedMoment({ name: 'drop', newAttempt: false, note: '' }, game, userState({ status: 'in_progress' }))).toBeNull();
        expect(
            recordedMoment({ name: 'drop', newAttempt: false, note: '' }, show, userState({ ...finished, watchedAt: '2026-03-01T20:00:00+00:00' })),
        ).toBeNull();
        expect(recordedMoment({ name: 'main' }, game, watched)).toBeNull();
    });
});

describe('the count field', () => {
    it('carries what is known of the attempt into each step', () => {
        const dropped = userState({ status: 'dropped', latestDropped: true, droppedAmount: 120 });

        expect(fieldAmount({ name: 'complete', newAttempt: false, note: '' }, game, dropped)).toBe(120);
        expect(fieldAmount({ name: 'complete', newAttempt: false, note: '' }, game, userState({ status: 'in_progress', progress: 60 }))).toBe(60);
        expect(fieldAmount({ name: 'complete', newAttempt: false, note: '' }, book, userState({ progress: 12 }))).toBe(400);
        expect(fieldAmount({ name: 'complete', newAttempt: true, note: '' }, book, userState())).toBe(400);
        expect(fieldAmount({ name: 'complete', newAttempt: true, note: '' }, game, userState())).toBeNull();
        expect(fieldAmount({ name: 'drop', newAttempt: false, note: '', completion }, game, userState({ watched: true, playedAmount: 1200 }))).toBe(
            600,
        );
        expect(fieldAmount({ name: 'drop', newAttempt: true, note: '' }, game, userState({ watched: true }))).toBeNull();
        expect(fieldAmount({ name: 'main' }, book, userState({ progress: 12 }))).toBe(12);
        expect(fieldAmount({ name: 'main' }, game, userState({ progress: 60 }))).toBeNull();
    });
});

describe('comic and show status parity', () => {
    const comic = mediaSummary({ type: 'comic', ref: '42', progressTotal: 10 });
    const issue = mediaSummary({ type: 'issue', ref: '42:99', number: 4, extra: { issueNumber: '500A' } });

    function decisions(media: MediaSummary, values: Partial<UserMediaState>) {
        const state = userState(values);
        const history = state.plays > 0 && media.type !== 'show' && media.type !== 'comic';
        const rows = rowItems(media, state, { history, cycles: state.cycle > 1 }, { count: state.plays, last: null });
        return {
            primary: primaryAction(media, state),
            rows: rows.map(({ id, look, leads }) => ({ id, look, leads })),
            choices: choiceItems(media, state).map(({ id, current, look, leads }) => ({
                id,
                current,
                look,
                leads,
                status: choiceStatus(media, id),
                removes: removesCompletion(media, state, id),
            })),
            amount: dropAmount(media, '', undefined),
        };
    }

    it.each<[string, Partial<UserMediaState>]>([
        ['fresh', {}],
        ['only skipped', { watchedEpisodes: 0, skippedEpisodes: 3, remainingEpisodes: 7, nextEpisode: pointer(4) }],
        ['all skipped', { watchedEpisodes: 0, skippedEpisodes: 10, remainingEpisodes: 0 }],
        ['on hold before reading', { status: 'on_hold' }],
        ['dropped before reading', { status: 'dropped' }],
        ['reading', midway],
        ['reread with skips', { ...midway, skippedEpisodes: 2, remainingEpisodes: 5, plays: 4 }],
        ['paused', { ...midway, status: 'on_hold' }],
        ['dropped', { ...midway, status: 'dropped', canStartOver: true }],
        ['finished', { ...finished, canStartOver: true }],
        ['dropped after completion', { ...finished, status: 'dropped', canStartOver: true }],
        ['finished with skips', { ...finished, watchedEpisodes: 5, skippedEpisodes: 5, canStartOver: true }],
        ['new issue after completion', { ...midway, completedCycles: 1 }],
        ['fresh cycle', { watchedEpisodes: 0, inProgress: true, cycle: 2, nextEpisode: pointer(1), plays: 12 }],
        ['rereading', { ...midway, cycle: 2, completedCycles: 1, plays: 15 }],
        ['paused second cycle', { ...midway, status: 'on_hold', cycle: 2, plays: 15 }],
        ['dropped second cycle', { ...midway, status: 'dropped', canStartOver: true, cycle: 2, plays: 15 }],
        ['completed twice', { ...finished, cycle: 2, completedCycles: 2, canStartOver: true, plays: 24 }],
    ])('offers the same commands, icons and choices as a show when %s', (_, state) => {
        const nextEpisode = state.nextEpisode ? { ...state.nextEpisode, type: 'issue', ref: '42:99', seasonNumber: null, issueNumber: '500A' } : null;
        expect(decisions(comic, { ...state, nextEpisode })).toEqual(decisions(show, state));
    });

    it.each<[string, Partial<UserMediaState>]>([
        ['new', {}],
        ['skipped', { status: 'dropped', latestDropped: true }],
        ['read from a legacy total', { watched: true }],
        ['read', { watched: true, plays: 1 }],
        ['reread', { watched: true, plays: 2 }],
        ['read in an earlier cycle', { cycle: 2, watched: false, plays: 3 }],
        ['skipped in the current cycle', { cycle: 2, status: 'dropped', latestDropped: true, plays: 3 }],
        ['reread in the current cycle', { cycle: 2, watched: true, plays: 4 }],
    ])('offers the same commands as an episode when %s', (_, state) => {
        expect(decisions(issue, state)).toEqual(decisions(episode, state));
    });

    it('can clear a series consisting entirely of skips without pretending a first issue is available', () => {
        const state = { watchedEpisodes: 0, airedEpisodes: 10, skippedEpisodes: 10, remainingEpisodes: 0 };
        expect(primaryAction(comic, userState(state))).toBeNull();
        expect(labels(comic, state)).toEqual(['Put on hold', 'Drop', 'Mark as unread']);
    });
});

it('distinguishes a confirmed absence of releases from unknown availability for both kinds of series', () => {
    const comic = mediaSummary({ type: 'comic', ref: '42', progressTotal: 6 });
    const zero = userState({ airedEpisodes: 0, nextEpisode: null });
    const unknown = userState({ airedEpisodes: null, nextEpisode: null });
    expect(primaryAction(comic, zero)).toBeNull();
    expect(labels(comic, zero)).toEqual(['Put on hold', 'Drop']);
    expect(primaryAction(comic, unknown)).toBe('nextEpisode');
    expect(labels(comic, unknown)).toContain('Read the whole comic');
    expect(labels(comic, { airedEpisodes: 4 })).toContain('Read all 4 issues');
    expect(primaryAction(show, zero)).toBeNull();
    expect(labels(show, zero)).toEqual(labels(comic, zero));
    expect(primaryAction(show, unknown)).toBe('nextEpisode');
    expect(labels(show, unknown)).toContain('Watch the whole show');
    expect(primaryAction(season, zero)).toBeNull();
    expect(labels(season, zero)).not.toContain('Watch the whole season');
});
