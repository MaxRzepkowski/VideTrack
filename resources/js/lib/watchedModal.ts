import { leafCode, showTitleOf } from '@/lib/badges';
import { countLabel } from '@/lib/counts';
import { dateTimeInputInstant, episodeCode, formatTimestampDate, todayDateKey } from '@/lib/format';
import { isPlayable, usesIssues } from '@/lib/mediaTypes';
import { formatProgress, isPositionCounter, playActionLabels } from '@/lib/progress';
import { releaseDayOf } from '@/lib/releases';
import { shownStatus, shownStatusVisual } from '@/lib/status';
import type { RowTint } from '@/lib/ui';
import type { EarlierRun, EpisodePointer, UserMediaState } from '@/types/generated';
import type { IsoInstant, MediaSummary, WatchedAtChoice } from '@/types/media';
import { trans } from 'laravel-vue-i18n';

/*
 * The status window's header and its one action: how where the title stands
 * is worded, what the action says, the moment it writes, and the colour of
 * each kind of write. Pure — the window hands in the title and the state the
 * server last sent. Its rows and lists are `statusWindow`.
 */

/** When the play happened, as the date line offers it; `recorded` keeps the date of the entry a step corrects or turns into another. */
export type WhenMode = 'now' | 'custom' | 'release' | 'recorded' | 'unknown';

/** The line under the title: where it stands, in the status card's words and colour. */
export interface StatusCaption {
    parts: (string | null)[];
    color: string;
}

/**
 * Where the title stands today, in the same words and colours the status card
 * on the page uses — the status and its counter as two facts, which `MetaLine`
 * keeps apart. Null when the user has no relationship with the title yet:
 * naming the media type instead says nothing the page did not already.
 *
 * `counterShown`: the counter field is on screen carrying the live progress.
 * Repeating that number up here in a second wording ("Reading | 10 pages")
 * would state the same fact twice, so the caption then names the status alone.
 */
export function statusCaption(media: MediaSummary, state: UserMediaState, counterShown: boolean): StatusCaption | null {
    const withAmount = (label: string, amount: number | null): (string | null)[] => [label, formatProgress(media, amount)];

    const shown = shownStatus(state, !isPlayable(media));

    if (shown === null) {
        return null;
    }

    const color = shownStatusVisual(shown).color;

    switch (shown) {
        case 'dropped':
            return { parts: withAmount(trans('common.dropped'), state.droppedAmount), color };
        case 'onHold':
            return { parts: withAmount(trans('common.on_hold'), counterShown ? null : state.progress), color };
        case 'inProgress':
            return {
                parts: withAmount(isPositionCounter(media) ? trans('media.reading') : trans('media.playing'), counterShown ? null : state.progress),
                color,
            };
        case 'watched':
            return { parts: withAmount(isPlayable(media) ? playActionLabels(media).done : trans('common.completed'), state.playedAmount), color };
        case 'underWay':
            return { parts: [trans('common.in_progress')], color };
    }
}

/**
 * What logging progress says: a game session adds hours, a position counter
 * saves where the reader is, and nothing logged yet opens the attempt.
 */
export function sessionLabel(media: MediaSummary, state: UserMediaState): string {
    if (!(state.progress ?? 0)) {
        return playActionLabels(media).start ?? trans('media.add_session');
    }

    return isPositionCounter(media) ? trans('media.save_progress') : trans('media.add_session');
}

export function nextPartAction(media: MediaSummary, state: UserMediaState): string {
    if (usesIssues(media.type)) {
        if (!(state.watchedEpisodes || state.skippedEpisodes)) {
            return trans('media.read_first_issue');
        }
        const code = state.nextEpisode ? nextPartCode(state.nextEpisode) : null;

        return code ? trans('media.read_issue_code', { code }) : trans('media.read_next_issue');
    }

    return state.nextEpisode === null && (state.watchedEpisodes ?? 0) === 0 ? trans('media.watch_the_first_episode') : nextEpisodeLabel(state);
}

/**
 * The moment to write, as the API takes it. A `datetime-local` value is naive
 * wall time in the viewer's timezone — it leaves the client as a universal
 * instant, and so does the date of an entry being turned into another. Null
 * while the picked date is not a date.
 */
export function watchedAtChoice(mode: WhenMode, date: string, recorded: string | null = null, occurrence?: string): WatchedAtChoice | null {
    if (mode === 'recorded') {
        return recorded === null ? null : (new Date(recorded).toISOString() as IsoInstant);
    }

    if (mode !== 'custom') {
        return mode;
    }

    const picked = dateTimeInputInstant(date, occurrence);

    return picked === null || picked.getTime() > Date.now() ? null : (picked.toISOString() as IsoInstant);
}

/** A series dates each part separately. A single reading needs a release day on the account calendar. */
export function canUseReleaseDate(media: MediaSummary): boolean {
    if (!isPlayable(media)) return true;

    const day = releaseDayOf(media.releaseDate, media.releaseTime);
    return media.releaseDate !== null && day !== null && day <= todayDateKey();
}

/** What kind of write the dialog's one action is, which its colour says: logging a play, logging progress, dropping, pausing. */
export type ActionTone = 'watched' | 'progress' | 'drop' | 'hold';

/**
 * The colours of a kind of write, decided once: the fill of its button (with
 * the ink on it), the colour of its words elsewhere, and the tint of its row.
 */
export const TONE_LOOK: Record<ActionTone, { fill: string; color: string; tint: RowTint }> = {
    watched: { fill: 'bg-action-watched text-on-bright', color: 'var(--color-action-watched)', tint: 'watched' },
    progress: { fill: 'bg-brand text-on-accent', color: 'var(--color-status-progress)', tint: 'progress' },
    drop: { fill: 'bg-remove text-on-remove', color: 'var(--color-remove)', tint: 'remove' },
    hold: { fill: 'bg-status-onhold text-on-bright', color: 'var(--color-status-onhold)', tint: 'hold' },
};

/** The issue's position in reading order is never its printed number. */
export function nextPartCode(next: EpisodePointer, season: number | null = null): string | null {
    if (usesIssues(next.type)) {
        return next.issueNumber ? '#' + next.issueNumber : null;
    }
    return episodeCode(next.seasonNumber ?? season ?? 0, next.number ?? 0);
}

/** The offer to mark the episodes before one along with it: how many, and from which to which. */
export function earlierEpisodesLabel(run: EarlierRun): string {
    const range = [...new Set([nextPartCode(run.first), nextPartCode(run.last)])].join('–');

    return countLabel('media.mark_earlier_episodes', run.count, { range });
}

/** The episode a show or a season is at, as the button that watches it names it: "Watch S02E04". */
export function nextEpisodeLabel(state: UserMediaState): string {
    const next = state.nextEpisode;

    return next !== null && next.seasonNumber !== null && next.number !== null
        ? trans('media.watch_episode_code', { code: episodeCode(next.seasonNumber, next.number) })
        : trans('media.watch_the_next_episode');
}

/**
 * The facts under the title beside the status: an episode's code, the show a
 * season belongs to, how many episodes an untouched show holds, the day a
 * title was dropped (when no amount says more).
 */
export function statusFacts(media: MediaSummary, state: UserMediaState, withCaption: boolean): string[] {
    const issues = usesIssues(media.type);
    const total = state.airedEpisodes ?? 0;
    const untouchedRun = !withCaption && !isPlayable(media) && total > 0;
    const droppedOn = state.status === 'dropped' && (!isPlayable(media) || !state.droppedAmount) ? formatTimestampDate(state.droppedAt) : null;

    return [
        leafCode(media),
        showTitleOf(media),
        untouchedRun ? countLabel(issues ? 'common.count_issue' : 'common.count_episode', total) : null,
        droppedOn,
    ].filter((fact): fact is string => fact !== null);
}
