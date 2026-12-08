import { nextEpisodeAction, nextEpisodeLabel, sessionLabel, statusCaption, statusFacts, watchedAtChoice } from '@/lib/watchedModal';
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
    it('passes now and release through, and a picked wall time as an instant', () => {
        expect(watchedAtChoice('now', '')).toBe('now');
        expect(watchedAtChoice('release', '')).toBe('release');
        expect(watchedAtChoice('custom', '2026-10-10T14:05')).toBe(new Date(2026, 9, 10, 14, 5).toISOString());
    });

    it("reads the picked wall time in the viewer's timezone", () => {
        setPageProps({ auth: { user: { id: 1, name: 'Alex', username: 'alex', preferences: { timezone: 'Europe/Warsaw' } } } });

        expect(watchedAtChoice('custom', '2026-10-10T20:00')).toBe('2026-10-10T18:00:00.000Z');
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
        expect(nextEpisodeAction(userState())).toBe('Watch the first episode');
        expect(nextEpisodeAction(userState({ watchedEpisodes: 3 }))).toBe('Watch the next episode');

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
