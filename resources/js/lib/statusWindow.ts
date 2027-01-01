import { hasUserStatus, isPlayable } from '@/lib/mediaTypes';
import { hasProgress, isPositionCounter, progressFromInput, progressInputMax, progressToInput } from '@/lib/progress';
import { shownStatus } from '@/lib/status';
import type { AttemptStatus, PositionStatus, UserMediaState, WatchCycleSummary } from '@/types/generated';
import type { MediaSummary, PlayEntry } from '@/types/media';

/*
 * The status window's decisions, apart from its screen and its words: what it
 * leads with, which rows stand under that, and what "Change status" and "Add
 * a viewing" offer. One model for every type: changing the status changes
 * the CURRENT attempt, adding one opens a NEW attempt beside the history.
 */

/** What the window is about, which decides the statuses it knows and what it leads with. */
export type WindowKind = 'film' | 'counter' | 'series' | 'season' | 'episode';

/** Where the current attempt stands. */
export type Standing = 'none' | 'progress' | 'hold' | 'dropped' | 'done';

/** The natural next thing to do, the window's one big button. */
export type Primary = 'mark' | 'session' | 'nextEpisode';

export type CycleTarget = Pick<UserMediaState, 'cycle' | 'cycleId'>;

/** Undoing a reset frees its number for reuse. Keep the identity shown when the question opened. */
export function cycleSnapshot(source: UserMediaState | WatchCycleSummary): CycleTarget {
    return { cycle: 'cycle' in source ? source.cycle : source.number, cycleId: source.cycleId };
}

export function sameCycle(target: CycleTarget, current: CycleTarget | null): boolean {
    return current !== null && target.cycle === current.cycle && target.cycleId === current.cycleId;
}

/** A status the current attempt can take; `clear` takes a hold or a drop off without giving another. */
export type StatusChoice = 'progress' | 'done' | 'hold' | 'drop' | 'clear';

/**
 * A row under the window's one action: a write of its own, a step to one or to
 * a list (change the status, add an attempt), a link, or the history.
 */
export type WindowRow =
    | 'wholeRun'
    | 'complete'
    | 'hold'
    | 'drop'
    | 'change'
    | 'add'
    | 'startOver'
    | 'skip'
    | 'unskip'
    | 'watchAgain'
    | 'toShow'
    | 'correctTotal'
    | 'unmark'
    | 'removeProgress'
    | 'cycles'
    | 'history';

/** A view of the window: the one it opens on, a list to choose from, or a step with one action. */
export type WindowStep =
    | { name: 'main' }
    | { name: 'change'; completion?: PlayEntry }
    | { name: 'add' }
    | { name: 'complete' | 'drop'; newAttempt: boolean; note: string; completion?: PlayEntry }
    | { name: 'edit'; play: PlayEntry }
    | { name: 'correct' }
    | { name: 'cycles' };

export function windowKind(media: MediaSummary): WindowKind {
    if (!isPlayable(media)) {
        return hasUserStatus(media) ? 'series' : 'season';
    }

    if (!hasUserStatus(media)) {
        return 'episode';
    }

    return hasProgress(media) ? 'counter' : 'film';
}

export function standing(media: MediaSummary, state: UserMediaState): Standing {
    switch (shownStatus(state, !isPlayable(media))) {
        case 'dropped':
            return 'dropped';
        case 'onHold':
            return 'hold';
        case 'inProgress':
        case 'underWay':
            return 'progress';
        case 'watched':
            return 'done';
        case null:
            return 'none';
    }
}

/** A season skipped on its own, not dropped with its show. */
export function skippedSeason(media: MediaSummary, state: UserMediaState): boolean {
    return windowKind(media) === 'season' && state.status === 'dropped' && !state.statusInherited;
}

/** A missing release count is unknown. A confirmed zero rules out marking a part. */
export function noReleasedParts(state: UserMediaState): boolean {
    return state.airedEpisodes === 0 && state.nextEpisode === null;
}

/**
 * An episode left to watch in a show or a season. A show nobody touched carries
 * no tree yet (nothing is stored before the first write), so it has no pointer,
 * and its first episode is exactly what the button is for.
 */
export function episodeLeft(state: UserMediaState): boolean {
    return !noReleasedParts(state) && !state.watched && (state.nextEpisode !== null || !(state.watchedEpisodes || state.skippedEpisodes));
}

/** What the window leads with; a finished title has no next thing to do. */
export function primaryAction(media: MediaSummary, state: UserMediaState): Primary | null {
    const at = standing(media, state);

    switch (windowKind(media)) {
        case 'film':
            return at === 'none' ? 'mark' : null;
        case 'episode':
            return at === 'done' ? null : 'mark';
        case 'counter':
            return at === 'done' ? null : 'session';
        case 'season':
            return !skippedSeason(media, state) && episodeLeft(state) ? 'nextEpisode' : null;
        case 'series':
            return episodeLeft(state) ? 'nextEpisode' : null;
    }
}

/**
 * The rows under the window's action, in their order: what to watch beyond
 * one episode; the statuses as commands while there is none, else the way to
 * change it; a new attempt beside the history; then the tools.
 */
export function windowRows(media: MediaSummary, state: UserMediaState, has: { history: boolean; cycles: boolean }): WindowRow[] {
    const kind = windowKind(media);
    const at = standing(media, state);
    const rows: WindowRow[] = [];
    const offer = (row: WindowRow, when: boolean): void => {
        if (when) {
            rows.push(row);
        }
    };

    switch (kind) {
        case 'film':
        case 'counter':
            // The window leads with completing a film and with a session of a counter.
            offer('complete', at === 'none' && kind === 'counter');
            offer('hold', at === 'none');
            offer('drop', at === 'none');
            offer('change', at !== 'none');
            offer('add', state.canStartOver);
            offer('correctTotal', kind === 'counter' && !isPositionCounter(media) && attemptOpen(state) && (state.progress ?? 0) > 0);
            offer('removeProgress', state.status === 'in_progress');
            break;
        case 'series':
            offer('wholeRun', !noReleasedParts(state) && !state.watched && !(state.skippedEpisodes && !state.remainingEpisodes));
            offer('hold', at === 'none');
            offer('drop', at === 'none');
            offer('change', at !== 'none');
            offer('startOver', state.canStartOver);
            offer('unmark', unmarkCount(media, state) > 0);
            offer('cycles', has.cycles);
            break;
        case 'season':
            offer('wholeRun', !noReleasedParts(state) && !state.watched);
            offer('skip', !state.watched && state.status === null);
            offer('unskip', skippedSeason(media, state));
            // The show's status changes on the show's page.
            offer('toShow', state.statusInherited);
            offer('unmark', unmarkCount(media, state) > 0);
            break;
        case 'episode':
            offer('skip', at === 'none');
            offer('watchAgain', at === 'done');
            offer('unskip', at === 'dropped');
            offer('unmark', at === 'done');
            break;
    }

    offer('history', has.history);

    return rows;
}

/** An attempt is open: being played, or paused. */
function attemptOpen(state: UserMediaState): boolean {
    return state.status === 'in_progress' || state.status === 'on_hold';
}

const CHOICES: Record<'film' | 'counter' | 'series', StatusChoice[]> = {
    film: ['done', 'hold', 'drop', 'clear'],
    counter: ['progress', 'done', 'hold', 'drop'],
    series: ['progress', 'hold', 'drop', 'clear'],
};

const CURRENT: Record<Standing, StatusChoice | null> = { none: null, progress: 'progress', done: 'done', hold: 'hold', dropped: 'drop' };

/** The status the current attempt has, as "Change status" names it; null for a title with none. */
export function currentChoice(media: MediaSummary, state: UserMediaState): StatusChoice | null {
    return CURRENT[standing(media, state)];
}

/**
 * What "Change status" lists: the type's statuses, the current one marked,
 * leaving out what cannot be reached from here. A show is in progress through
 * its episodes, so only a pause or a drop with something watched resumes into
 * it, and a show finished has no "in progress" to go back to; a film has no
 * "in progress" at all, it takes its hold or its drop off instead.
 */
export function statusChoices(media: MediaSummary, state: UserMediaState): { choice: StatusChoice; current: boolean }[] {
    const kind = windowKind(media);

    if (kind !== 'film' && kind !== 'counter' && kind !== 'series') {
        return [];
    }

    const at = standing(media, state);
    const current = currentChoice(media, state);
    const watchedSome = (state.watchedEpisodes ?? 0) > 0;
    const reachable = (choice: StatusChoice): boolean => {
        switch (choice) {
            case 'progress':
                return kind === 'counter' || at === 'hold' || (at === 'dropped' && watchedSome);
            case 'done':
                return kind !== 'series';
            case 'clear':
                return kind === 'film' ? at === 'hold' || at === 'dropped' : kind === 'series' && at === 'dropped' && !watchedSome;
            case 'hold':
            case 'drop':
                return true;
        }
    };

    return CHOICES[kind].filter((choice) => choice === current || reachable(choice)).map((choice) => ({ choice, current: choice === current }));
}

/** Only a finished title with its own status changes an entry in place. */
export function changesCompletion(media: MediaSummary, state: UserMediaState): boolean {
    const kind = windowKind(media);

    return (kind === 'film' || kind === 'counter') && standing(media, state) === 'done';
}

/**
 * The server lists entries newest first, breaking ties by id. The card and
 * history arrive separately. A different count, date or total means the
 * entry on screen may no longer be the one this history would select.
 */
export function visibleCompletion(state: UserMediaState, plays: PlayEntry[]): PlayEntry | null {
    const latest = plays.find((play) => play.cycle === state.cycle);

    if (!latest || latest.outcome !== 'completed' || !Number.isSafeInteger(latest.id) || latest.id <= 0) {
        return null;
    }

    const moment = (at: string | null): number | null => (at === null ? null : Date.parse(at));

    if (moment(latest.watchedAt) !== moment(state.watchedAt)) {
        return null;
    }

    const count = plays.filter((play) => play.outcome === 'completed').length;
    const total = plays.reduce((sum, play) => sum + (play.amount ?? 0), 0);

    return count === state.plays && total === (state.playedAmount ?? 0) ? latest : null;
}

/** A status that takes the completion out of the history, which asks first. */
export function removesCompletion(media: MediaSummary, state: UserMediaState, choice: StatusChoice): boolean {
    return changesCompletion(media, state) && (choice === 'progress' || choice === 'hold');
}

/** The step finishing and dropping open first, for a date and a count; anything else writes at once. */
export function stepOf(choice: StatusChoice | AttemptStatus): 'complete' | 'drop' | null {
    switch (choice) {
        case 'done':
        case 'completed':
            return 'complete';
        case 'drop':
        case 'dropped':
            return 'drop';
        default:
            return null;
    }
}

/**
 * The status a choice that writes at once sends. A show is in progress through
 * its episodes, so resuming it is taking its status off, as clearing is.
 */
export function choiceStatus(media: MediaSummary, choice: StatusChoice): PositionStatus | null {
    switch (choice) {
        case 'hold':
            return 'on_hold';
        case 'progress':
            return windowKind(media) === 'counter' ? 'in_progress' : null;
        default:
            return null;
    }
}

/**
 * What "Add a viewing" offers: a new attempt in each status the type knows. One
 * attempt is open at a time, so beside an open one only a closed one is added.
 */
export function attemptChoices(media: MediaSummary, state: UserMediaState): AttemptStatus[] {
    const all: AttemptStatus[] =
        windowKind(media) === 'film' ? ['completed', 'on_hold', 'dropped'] : ['in_progress', 'completed', 'on_hold', 'dropped'];

    return attemptOpen(state) ? all.filter((status) => status === 'completed' || status === 'dropped') : all;
}

/**
 * A series reset clears reads and skips in the active cycle. A season
 * without counters (specials) counts its plays. A single part stays one
 * even if its history contains several readings.
 */
export function unmarkCount(media: MediaSummary, state: UserMediaState): number {
    if (isPlayable(media)) return 1;

    const watched = state.watchedEpisodes ?? state.plays;
    return windowKind(media) === 'series' ? watched + (state.skippedEpisodes ?? 0) : watched;
}

/**
 * The moment of the entry a step turns into another: a completion becoming a
 * drop, a drop becoming a completion. The attempt ended when it ended, so that
 * day is offered for the new entry. An entry being corrected offers the date
 * it has; null where the step writes a new one.
 */
export function recordedMoment(step: WindowStep, media: MediaSummary, state: UserMediaState): string | null {
    if (step.name === 'edit') {
        return step.play.watchedAt;
    }

    const kind = windowKind(media);

    // Only a title of its own turns one entry into another; a new attempt writes its own.
    if ((step.name !== 'complete' && step.name !== 'drop') || step.newAttempt || (kind !== 'film' && kind !== 'counter')) {
        return null;
    }

    const at = standing(media, state);

    if (step.name === 'drop') {
        return step.completion?.watchedAt ?? null;
    }

    return at === 'dropped' ? state.droppedAt : null;
}

/**
 * What the count field holds in a step, in the type's stored unit (null for
 * an empty field). A game session starts empty because it ADDS; a position
 * counter starts at the page the reader is on; finishing carries what the
 * attempt counted (its sessions, or the hours its drop froze; a book read to
 * its end); dropping a finished title keeps what the completion
 * recorded; a new attempt starts empty, or read to its end.
 */
export function fieldAmount(step: WindowStep, media: MediaSummary, state: UserMediaState): number | null {
    const counter = isPositionCounter(media);
    const progress = state.progress ?? 0;
    const total = progressInputMax(media);

    switch (step.name) {
        case 'complete': {
            if (step.newAttempt) {
                return counter ? total : null;
            }

            // A dropped attempt is finished with what its drop froze; an open one with its counter.
            const counted = state.latestDropped ? (state.droppedAmount ?? 0) : progress;

            return counter ? (total ?? counted) : counted;
        }
        case 'drop':
            return step.newAttempt ? null : step.completion ? step.completion.amount : progress;
        case 'edit':
            return step.play.amount;
        case 'correct':
            return progress;
        default:
            return counter ? progress : null;
    }
}

/** Leave an unchanged completion's exact count on the server, even if its hours were rounded for display. */
export function dropAmount(media: MediaSummary, input: string | number, completion?: PlayEntry): number | null {
    if (!hasProgress(media) || (completion && String(input) === progressToInput(media, completion.amount))) {
        return null;
    }

    return progressFromInput(media, input);
}
