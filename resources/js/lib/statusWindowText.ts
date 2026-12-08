import { formatDateTime } from '@/lib/format';
import { formatProgress, hasProgress, isPositionCounter, playActionLabels, progressUnit } from '@/lib/progress';
import { skippedSeason, standing, unmarkCount, windowKind, type StatusChoice, type WindowRow } from '@/lib/statusWindow';
import type { AttemptStatus, UserMediaState } from '@/types/generated';
import type { MediaSummary } from '@/types/media';
import { trans, transChoice } from 'laravel-vue-i18n';

/*
 * The status window's words: what each row, status and new attempt is called,
 * and what it says it does to this title.
 */

/** A line of the window: its name and what it does. */
export interface WindowText {
    label: string;
    description: string;
}

/** The history a row sums up: how many plays, and the latest one's moment. */
export interface HistorySummary {
    count: number;
    last: string | null;
}

/** The row that adds an attempt, in the type's word: a viewing, a playthrough, a reading. */
export function addLabel(media: MediaSummary): string {
    switch (progressUnit(media)) {
        case null:
            return trans('media.add_a_viewing');
        case 'minutes':
            return trans('media.add_a_playthrough');
        default:
            return trans('media.add_a_reading');
    }
}

/** What completing writes, said before it happens. */
export function completeDescription(media: MediaSummary, state: UserMediaState): string {
    if (!hasProgress(media)) {
        return trans('media.saved_in_history_with_its_date');
    }

    if (isPositionCounter(media)) {
        return trans('media.saved_in_history_read_to_the_end');
    }

    return (state.progress ?? 0) > 0 ? trans('media.saved_in_history_with_the_hours_played') : trans('media.saved_in_history_with_or_without_hours');
}

/**
 * What taking a completion out of the history costs, asked before it happens:
 * a film loses the viewing whole; a counter keeps what it counted in the
 * attempt that opens.
 */
export function completionRemovalWarning(media: MediaSummary): string {
    switch (progressUnit(media)) {
        case null:
            return trans('media.the_viewing_leaves_your_history_and');
        case 'minutes':
            return trans('media.the_completion_leaves_your_history_hours_stay');
        default:
            return trans('media.the_completion_leaves_your_history_progress_stays');
    }
}

/** What dropping does, said before it happens. */
export function dropDescription(media: MediaSummary): string {
    return episodic(media) ? trans('media.you_stop_watching_it') : trans('media.saved_in_history_as_an_unfinished_attempt');
}

/** What pausing does: a title that counts its progress keeps it; a film is set aside for later. */
function holdDescription(media: MediaSummary): string {
    return hasProgress(media) ? trans('media.the_progress_stays') : trans('media.set_aside_for_later');
}

/**
 * A show, a season or an episode: its rows say what happens to the watching,
 * not where Up Next moves or which entries leave the history — the episodes
 * themselves show that, and said under every row it reads as noise.
 */
function episodic(media: MediaSummary): boolean {
    const kind = windowKind(media);

    return kind === 'series' || kind === 'season' || kind === 'episode';
}

export function rowText(row: WindowRow, media: MediaSummary, state: UserMediaState, history: HistorySummary): WindowText {
    switch (row) {
        case 'wholeRun':
            return wholeRunText(media, state);
        case 'complete':
            return { label: playActionLabels(media).mark, description: completeDescription(media, state) };
        case 'hold':
            return { label: trans('media.put_on_hold'), description: holdDescription(media) };
        case 'drop':
            return { label: trans('media.drop'), description: dropDescription(media) };
        case 'change':
            return { label: trans('media.change_status'), description: '' };
        case 'add':
            return { label: addLabel(media), description: '' };
        case 'startOver':
            return { label: trans('media.watch_from_the_start'), description: trans('media.a_new_cycle_from_the_first_episode') };
        case 'skip':
            return skipText(media, state);
        case 'unskip':
            return {
                label: trans('media.remove_the_skip'),
                description:
                    windowKind(media) === 'season' ? trans('media.its_episodes_are_to_watch_again') : trans('media.the_episode_is_to_watch_again'),
            };
        case 'watchAgain':
            return { label: trans('media.watch_again'), description: trans('media.another_viewing_progress_unchanged') };
        case 'toShow':
            return { label: trans('media.go_to_the_show'), description: trans('media.the_shows_status_changes_there') };
        case 'correctTotal':
            return {
                label: trans('media.correct_the_total'),
                description: trans('media.logged_so_far_time', { time: formatProgress(media, state.progress) ?? '' }),
            };
        case 'unmark':
            return { label: trans('media.mark_as_unwatched'), description: unmarkDescription(media, state) };
        case 'removeProgress':
            return { label: trans('media.remove_progress'), description: trans('media.clears_the_progress_and_the_status') };
        case 'cycles':
            return {
                label: trans('media.watch_cycles'),
                description: transChoice('media.count_cycles_the_current_one_number', state.cycle, {
                    count: String(state.cycle),
                    number: String(state.cycle),
                }),
            };
        case 'history':
            return {
                label: trans('common.history'),
                description: transChoice('media.count_plays_last_on_date', history.count, {
                    count: String(history.count),
                    date: formatDateTime(history.last) ?? '',
                }),
            };
    }
}

/** Everything left in a show or a season, under the one episode the action takes. */
function wholeRunText(media: MediaSummary, state: UserMediaState): WindowText {
    const watched = state.watchedEpisodes ?? 0;
    const remaining = state.remainingEpisodes ?? 0;
    const aired = state.airedEpisodes ?? 0;
    const season = windowKind(media) === 'season';
    const count = (key: string, n: number): string => transChoice(key, n, { count: String(n) });

    let label: string;

    if (watched > 0 && remaining > 0) {
        label = count('media.watch_the_remaining_count_episodes', remaining);
    } else if (season) {
        label = trans('media.watch_the_whole_season');
    } else {
        label = aired > 0 ? count('media.watch_all_count_episodes', aired) : trans('media.watch_the_whole_show');
    }

    return { label, description: wholeRunDescription(media, state) };
}

function wholeRunDescription(media: MediaSummary, state: UserMediaState): string {
    if (state.statusInherited) {
        return trans('media.resumes_the_show');
    }

    if (skippedSeason(media, state)) {
        return trans('media.the_skip_is_removed');
    }

    const at = standing(media, state);

    return at === 'dropped' || at === 'hold' ? trans('media.resumes_with_the_same_date') : trans('media.with_the_same_date');
}

function skipText(media: MediaSummary, state: UserMediaState): WindowText {
    if (windowKind(media) === 'episode') {
        return { label: trans('media.skip_the_episode'), description: trans('media.you_move_on_to_the_next_episode') };
    }

    return {
        label: (state.watchedEpisodes ?? 0) > 0 ? trans('media.skip_the_rest_of_the_season') : trans('media.skip_the_season'),
        description: trans('media.you_move_on_to_the_next_season'),
    };
}

function unmarkDescription(media: MediaSummary, state: UserMediaState): string {
    if (windowKind(media) === 'episode') {
        return trans('media.the_episode_becomes_unwatched');
    }

    const count = unmarkCount(media, state);

    return transChoice('media.count_episodes_become_unwatched', count, { count: String(count) });
}

/** A status of the "Change status" list: its name, and what taking it does from where the title stands. */
export function choiceText(choice: StatusChoice, media: MediaSummary, state: UserMediaState, current: boolean): WindowText {
    const at = standing(media, state);
    const show = windowKind(media) === 'series';

    return { label: choiceLabel(choice, at === 'hold'), description: current ? trans('media.current_status') : changeDescription() };

    function changeDescription(): string {
        if (show) {
            switch (choice) {
                case 'progress':
                    return trans('media.resumes');
                case 'clear':
                    return trans('media.back_to_no_status');
                default:
                    return choice === 'hold' ? holdDescription(media) : dropDescription(media);
            }
        }

        switch (choice) {
            case 'progress':
                return at === 'dropped'
                    ? trans('media.resumes_the_drop_leaves_the_history')
                    : at === 'done'
                      ? trans('media.the_completion_leaves_the_history_progress_stays')
                      : trans('media.resumes');
            case 'done':
                return at === 'dropped' ? trans('media.the_drop_turns_into_a_completion') : completeDescription(media, state);
            case 'hold':
                if (at === 'dropped') {
                    return trans('media.the_drop_leaves_the_history');
                }

                if (at === 'done') {
                    return trans('media.the_completion_leaves_the_history');
                }

                return holdDescription(media);
            case 'drop':
                if (at === 'done') {
                    return trans('media.the_completion_turns_into_a_drop');
                }

                return dropDescription(media);
            case 'clear':
                return at === 'hold' ? trans('media.the_hold_is_removed') : trans('media.the_drop_leaves_the_history');
        }
    }

    function choiceLabel(of: StatusChoice, held: boolean): string {
        switch (of) {
            case 'progress':
                return trans('common.in_progress');
            case 'done':
                return playActionLabels(media).done;
            case 'hold':
                return trans('common.on_hold');
            case 'drop':
                return trans('common.dropped');
            case 'clear':
                return held ? trans('media.remove_the_hold') : trans('media.remove_the_drop');
        }
    }
}

/** A new attempt of the "Add a viewing" list, named for the type: playing again, read again, a rewatch on hold. */
export function attemptText(status: AttemptStatus, media: MediaSummary): WindowText {
    const description = trans('media.a_new_entry_the_earlier_ones_stay');
    const unit = progressUnit(media);
    const words: Record<AttemptStatus, string> =
        unit === null
            ? {
                  // A film is never in progress: attemptChoices() leaves it out.
                  in_progress: trans('media.watched_again'),
                  completed: trans('media.watched_again'),
                  on_hold: trans('media.rewatch_on_hold'),
                  dropped: trans('media.rewatch_dropped'),
              }
            : unit === 'minutes'
              ? {
                    in_progress: trans('media.playing_again'),
                    completed: trans('media.completed_again'),
                    on_hold: trans('media.new_playthrough_on_hold'),
                    dropped: trans('media.new_playthrough_dropped'),
                }
              : {
                    in_progress: trans('media.reading_again'),
                    completed: trans('media.read_again'),
                    on_hold: trans('media.new_reading_on_hold'),
                    dropped: trans('media.new_reading_dropped'),
                };

    return { label: words[status], description };
}
