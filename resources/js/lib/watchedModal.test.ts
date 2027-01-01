import {
    canUseReleaseDate,
    nextEpisodeLabel,
    nextPartAction,
    nextPartCode,
    sessionLabel,
    statusCaption,
    statusFacts,
    watchedAtChoice,
} from '@/lib/watchedModal';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { setPageProps } from '@/test/page';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

const movie = () => mediaSummary({ type: 'movie' });
const show = () => mediaSummary({ type: 'show', title: 'Severance' });
const game = () => mediaSummary({ type: 'game' });
const book = () => mediaSummary({ type: 'book', progressTotal: 400 });

describe('the caption under the title', () => {
    it('names the status in its colour, with its amount unless the field already shows it', () => {
        expect(statusCaption(game(), userState({ status: 'dropped', droppedAmount: 90 }), true)).toEqual({
            parts: ['Dropped', '1.5h'],
            color: 'var(--color-status-dropped)',
        });
        expect(statusCaption(book(), userState({ status: 'in_progress', progress: 10 }), true)?.parts).toEqual(['Reading', null]);
        expect(statusCaption(game(), userState({ status: 'in_progress', progress: 120 }), false)?.parts).toEqual(['Playing', '2h']);
        expect(statusCaption(movie(), userState({ status: 'on_hold' }), false)?.color).toBe('var(--color-status-onhold)');
    });

    it('says a container is completed or under way, and says nothing about an untouched title', () => {
        expect(statusCaption(show(), userState({ watched: true }), false)?.parts).toEqual(['Completed', null]);
        expect(statusCaption(movie(), userState({ watched: true }), false)?.parts).toEqual(['Watched', null]);
        expect(statusCaption(show(), userState({ watchedEpisodes: 2 }), false)?.parts).toEqual(['In progress']);
        expect(statusCaption(movie(), userState(), false)).toBeNull();
    });
});

describe('the moment to write', () => {
    it('passes now, release and a day nobody remembers through, and a picked wall time as an instant', () => {
        expect(watchedAtChoice('now', '')).toBe('now');
        expect(watchedAtChoice('unknown', '2026-10-09T14:05')).toBe('unknown');
        expect(watchedAtChoice('release', '')).toBe('release');
        expect(watchedAtChoice('custom', '2026-10-09T14:05')).toBe(new Date(2026, 9, 9, 14, 5).toISOString());
    });

    it("reads the picked wall time in the viewer's timezone", () => {
        setPageProps({ auth: { user: { id: 1, name: 'Alex', username: 'alex', preferences: { timezone: 'Europe/Warsaw' } } } });

        expect(watchedAtChoice('custom', '2026-03-29T02:30')).toBeNull();
        expect(watchedAtChoice('custom', '2025-10-26T02:30')).toBeNull();
        expect(watchedAtChoice('custom', '2025-10-26T02:30', null, '2025-10-26T00:30:00.000Z')).toBe('2025-10-26T00:30:00.000Z');
        expect(watchedAtChoice('custom', '2025-10-26T02:30', null, '2025-10-26T01:00:00.000Z')).toBeNull();
        expect(watchedAtChoice('custom', '2026-10-09T20:00')).toBe('2026-10-09T18:00:00.000Z');
    });

    it('refuses a picked date that is not a date', () => {
        expect(watchedAtChoice('custom', '')).toBeNull();
    });

    it('keeps the date of the entry turned into another, as an instant', () => {
        expect(watchedAtChoice('recorded', '', '2026-03-01T21:00:00+01:00')).toBe('2026-03-01T20:00:00.000Z');
        expect(watchedAtChoice('recorded', '')).toBeNull();
    });
});

describe('the one action', () => {
    it('starts, adds to or saves a counter', () => {
        expect(sessionLabel(game(), userState())).toBe('Start playing');
        expect(sessionLabel(game(), userState({ progress: 60 }))).toBe('Add session');
        expect(sessionLabel(book(), userState({ progress: 12 }))).toBe('Save progress');
    });

    it('names the episode a show is at, or its first one before anything is stored', () => {
        expect(nextPartAction(show(), userState())).toBe('Watch the first episode');
        expect(nextPartAction(show(), userState({ watchedEpisodes: 3 }))).toBe('Watch the next episode');

        expect(nextEpisodeLabel(userState({ nextEpisode: { type: 'episode', ref: 'x', title: 'Woe', number: 4, seasonNumber: 2 } }))).toBe(
            'Watch S02E04',
        );
        expect(nextEpisodeLabel(userState())).toBe('Watch the next episode');
    });
});

describe('the facts under the title', () => {
    it('names the code, the show, the size of an untouched cycle and the day of a drop', () => {
        expect(statusFacts(show(), userState({ airedEpisodes: 10 }), false)).toEqual(['10 episodes']);
        expect(statusFacts(show(), userState({ airedEpisodes: 10, watchedEpisodes: 3 }), true)).toEqual([]);
        expect(statusFacts(movie(), userState({ status: 'dropped', droppedAt: '2026-11-08T20:00:00Z' }), true)).toEqual(['November 8, 2026']);
    });
});

it('leaves legacy amounts out of all comic headers and shows the date of the drop', () => {
    const comic = mediaSummary({ type: 'comic' });
    const drop = userState({ status: 'dropped', droppedAt: '2026-11-08T20:00:00Z', droppedAmount: 1 });
    expect(statusCaption(comic, drop, false)?.parts).toEqual(['Dropped', null]);
    expect(statusFacts(comic, drop, true)).toEqual(['November 8, 2026']);
    expect(statusCaption(comic, userState({ status: 'on_hold', progress: 1 }), false)?.parts).toEqual(['On hold', null]);
    expect(statusCaption(comic, userState({ watched: true, playedAmount: 6 }), false)?.parts).toEqual(['Completed', null]);
});

it('uses the account calendar for release availability and never fabricates a printed number', () => {
    setPageProps({ auth: { user: { id: 1, name: 'Reader', username: 'reader', preferences: { timezone: 'Europe/Warsaw' } } } });
    expect(canUseReleaseDate(mediaSummary({ type: 'issue', releaseDate: null }))).toBe(false);
    expect(canUseReleaseDate(mediaSummary({ type: 'issue', releaseDate: '2026-10-10' }))).toBe(true);
    expect(canUseReleaseDate(mediaSummary({ type: 'issue', releaseDate: '2026-10-11' }))).toBe(false);
    expect(canUseReleaseDate(mediaSummary({ type: 'episode', releaseDate: '2026-10-10', releaseTime: '2026-10-10T23:10:00Z' }))).toBe(false);
    expect(canUseReleaseDate(mediaSummary({ type: 'comic', releaseDate: null }))).toBe(true);
    expect(watchedAtChoice('custom', '2026-10-10T14:01')).toBeNull();
    const nextEpisode = { type: 'issue', ref: '10:99', title: 'The Signal', number: 501, seasonNumber: null };
    expect(nextPartCode(nextEpisode)).toBeNull();
    const comic = mediaSummary({ type: 'comic' });
    expect(nextPartAction(comic, userState({ watchedEpisodes: 2, nextEpisode }))).toBe('Read the next issue');
    expect(nextPartAction(comic, userState({ watchedEpisodes: 0, nextEpisode: { ...nextEpisode, issueNumber: '0' } }))).toBe('Read the first issue');
});
