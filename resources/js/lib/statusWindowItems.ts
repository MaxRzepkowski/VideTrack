import { playActionLabels } from '@/lib/progress';
import { STATUS_VISUALS } from '@/lib/status';
import {
    attemptChoices,
    currentChoice,
    statusChoices,
    stepOf,
    windowRows,
    type StatusChoice,
    type WindowRow,
    type WindowStep,
} from '@/lib/statusWindow';
import { addLabel, attemptText, choiceText, cycleLabel, entryEditLabel, rowText, type HistorySummary, type WindowText } from '@/lib/statusWindowText';
import { showUrlOf } from '@/lib/urls';
import { TONE_LOOK, type ActionTone, type WhenMode } from '@/lib/watchedModal';
import type { AttemptStatus, UserMediaState } from '@/types/generated';
import type { MediaSummary } from '@/types/media';
import type { LucideIcon } from '@lucide/vue';
import {
    ArrowLeftRight,
    Ban,
    CheckCheck,
    CircleCheck,
    Clock,
    EyeOff,
    History,
    Pause,
    Pencil,
    Plus,
    Repeat,
    RotateCcw,
    SkipForward,
    Trash2,
    Tv,
    Undo2,
} from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';

/*
 * The status window's lines as it draws them: each row, status and new
 * attempt with its words, the glyph and colour of its kind of write, and
 * where it leads.
 */

/** A row's glyph and the kind of write it makes, whose colour it wears; `neutral` for one that writes nothing. */
export interface WindowLook {
    icon: LucideIcon;
    tone: ActionTone | 'neutral';
}

/** One line of the window: what it is called and does, how it looks, and where it leads. */
export interface StatusRowItem<Id extends string> extends WindowText {
    id: Id;
    look: WindowLook;
    /** A step of its own (an arrow on the right), or a part that unfolds under the row. */
    leads?: 'step' | 'unfold';
    /** The status the title has now, in a list of them. */
    current?: boolean;
    href?: string;
}

export const ROW_LOOK: Record<WindowRow, WindowLook> = {
    wholeRun: { icon: CheckCheck, tone: 'watched' },
    complete: { icon: CircleCheck, tone: 'watched' },
    hold: { icon: Pause, tone: 'hold' },
    drop: { icon: Ban, tone: 'drop' },
    change: { icon: ArrowLeftRight, tone: 'neutral' },
    add: { icon: Plus, tone: 'progress' },
    startOver: { icon: RotateCcw, tone: 'progress' },
    skip: { icon: SkipForward, tone: 'drop' },
    unskip: { icon: Undo2, tone: 'neutral' },
    watchAgain: { icon: Repeat, tone: 'watched' },
    toShow: { icon: Tv, tone: 'neutral' },
    correctTotal: { icon: Pencil, tone: 'neutral' },
    unmark: { icon: EyeOff, tone: 'drop' },
    removeProgress: { icon: Trash2, tone: 'drop' },
    cycles: { icon: Repeat, tone: 'neutral' },
    history: { icon: History, tone: 'neutral' },
};

export const CHOICE_LOOK: Record<StatusChoice, WindowLook> = {
    progress: { icon: STATUS_VISUALS.inProgress.icon, tone: 'progress' },
    done: { icon: STATUS_VISUALS.watched.icon, tone: 'watched' },
    hold: { icon: STATUS_VISUALS.onHold.icon, tone: 'hold' },
    drop: { icon: STATUS_VISUALS.dropped.icon, tone: 'drop' },
    clear: { icon: Undo2, tone: 'neutral' },
};

export const ATTEMPT_LOOK: Record<AttemptStatus, WindowLook> = {
    in_progress: { icon: Clock, tone: 'progress' },
    completed: { icon: STATUS_VISUALS.watched.icon, tone: 'watched' },
    on_hold: { icon: STATUS_VISUALS.onHold.icon, tone: 'hold' },
    dropped: { icon: STATUS_VISUALS.dropped.icon, tone: 'drop' },
};

/** The colour of a look's words, where a step names itself. */
export function lookColor(look: WindowLook): string {
    return look.tone === 'neutral' ? 'var(--color-ink-muted)' : TONE_LOOK[look.tone].color;
}

const LEADS: Partial<Record<WindowRow, 'step' | 'unfold'>> = {
    complete: 'step',
    drop: 'step',
    change: 'step',
    add: 'step',
    watchAgain: 'step',
    correctTotal: 'step',
    cycles: 'step',
    history: 'unfold',
};

/**
 * "Change status" keeps its own glyph in the colour of the status the title
 * has now, as the status card on the page colours it: the row says where the
 * change starts.
 */
function changeLook(media: MediaSummary, state: UserMediaState): WindowLook {
    const current = currentChoice(media, state);

    return current === null ? ROW_LOOK.change : { icon: ROW_LOOK.change.icon, tone: CHOICE_LOOK[current].tone };
}

/** The rows of the window as it opens, worded and dressed. */
export function rowItems(
    media: MediaSummary,
    state: UserMediaState,
    has: { history: boolean; cycles: boolean },
    history: HistorySummary,
    mode: WhenMode = 'now',
): StatusRowItem<WindowRow>[] {
    return windowRows(media, state, has).map((row) => ({
        id: row,
        ...rowText(row, media, state, history, mode),
        look: row === 'change' ? changeLook(media, state) : ROW_LOOK[row],
        leads: LEADS[row],
        // The show's status changes on the show's page.
        href: row === 'toShow' ? showUrlOf(media) : undefined,
    }));
}

/** "Change status": the statuses of the type, the current one marked; finishing and dropping take a date first. */
export function choiceItems(media: MediaSummary, state: UserMediaState): StatusRowItem<StatusChoice>[] {
    return statusChoices(media, state).map(({ choice, current }) => ({
        id: choice,
        ...choiceText(choice, media, state, current),
        look: CHOICE_LOOK[choice],
        current,
        leads: !current && stepOf(choice) !== null ? 'step' : undefined,
    }));
}

/** "Add a viewing": a new attempt in each status the type knows; a closed one takes a date first. */
export function attemptItems(media: MediaSummary, state: UserMediaState): StatusRowItem<AttemptStatus>[] {
    return attemptChoices(media, state).map((status) => ({
        id: status,
        ...attemptText(status, media),
        look: ATTEMPT_LOOK[status],
        leads: stepOf(status) !== null ? 'step' : undefined,
    }));
}

/** A step names itself under the title, in the colour of its write. */
export function stepTitle(step: WindowStep, media: MediaSummary, state: UserMediaState): { text: string; color: string } | null {
    switch (step.name) {
        case 'main':
            return null;
        case 'change':
            return { text: trans('media.change_status'), color: lookColor(changeLook(media, state)) };
        case 'add':
            return { text: addLabel(media), color: lookColor(ROW_LOOK.add) };
        case 'complete':
            return {
                text: step.newAttempt ? attemptText('completed', media).label : playActionLabels(media).mark,
                color: lookColor(ATTEMPT_LOOK.completed),
            };
        case 'drop':
            return { text: step.newAttempt ? attemptText('dropped', media).label : trans('media.drop'), color: lookColor(ATTEMPT_LOOK.dropped) };
        case 'edit':
            return { text: entryEditLabel(media), color: lookColor(ROW_LOOK.correctTotal) };
        case 'correct':
            return { text: trans('media.correct_the_total'), color: lookColor(ROW_LOOK.correctTotal) };
        case 'cycles':
            return { text: cycleLabel(media), color: lookColor(ROW_LOOK.cycles) };
    }
}
