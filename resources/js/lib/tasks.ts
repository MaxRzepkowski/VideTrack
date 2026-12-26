import { formatDateTime, formatNumber, formatTime, localDateKey, todayDateKey } from '@/lib/format';
import type { CheckLevel, HealthRow, HealthUnit, TaskRunStatus, TasksPage, WordedLine } from '@/types/generated';
import { CircleCheck, CircleX, Clock, LoaderCircle, TriangleAlert, type LucideIcon } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';

/** @view How a run's ending reads: its word, its icon and their colour. */
export interface StatusLook {
    label: string;
    icon: LucideIcon;
    /** The colour of the icon and the word. */
    tone: string;
    spin?: boolean;
}

export function statusLook(status: TaskRunStatus): StatusLook {
    switch (status) {
        case 'pending':
            return { label: trans('tasks.pending'), icon: Clock, tone: 'text-ink-muted' };
        case 'started':
            return { label: trans('tasks.started'), icon: LoaderCircle, tone: 'text-status-progress', spin: true };
        case 'success':
            return { label: trans('tasks.success'), icon: CircleCheck, tone: 'text-success' };
        case 'failure':
            return { label: trans('tasks.failed'), icon: CircleX, tone: 'text-danger' };
    }
}

/** Queued or at work: the page asks again until it ends. */
export function isUnderWay(status: TaskRunStatus | null): boolean {
    return status === 'pending' || status === 'started';
}

/** A tasks page with a run queued or at work, its own or a scheduled task's: the page asks again until it ends. */
export function hasWorkUnderWay(page: TasksPage): boolean {
    return page.runs.some((run) => isUnderWay(run.status)) || (page.schedule ?? []).some((entry) => isUnderWay(entry.lastStatus));
}

/** @view How a line of a check reads: its icon and the colour of both. */
export interface LevelLook {
    icon: LucideIcon;
    tone: string;
}

/** A check's line in the run's colours: well as a success, passing as on hold, the admin's to fix as a failure. */
export function levelLook(level: CheckLevel): LevelLook {
    switch (level) {
        case 'ok':
            return { icon: CircleCheck, tone: 'text-success' };
        case 'warning':
            return { icon: TriangleAlert, tone: 'text-status-onhold' };
        case 'problem':
            return { icon: CircleX, tone: 'text-danger' };
    }
}

/**
 * A moment as every time on these pages is written: in the viewer's timezone
 * and time format, by the hour alone when it is today.
 */
export function writtenMoment(moment: string): string {
    return (localDateKey(moment) === todayDateKey() ? formatTime(moment) : formatDateTime(moment)) ?? '';
}

/** A sentence the server worded, its moments written here. */
export function wordedText(line: WordedLine): string {
    return Object.entries(line.moments).reduce((text, [name, moment]) => text.replaceAll(`:${name}`, writtenMoment(moment)), line.text);
}

/** Sentences the server worded, run together the way the language does: a space between them, or none. */
export function wordedParagraph(lines: WordedLine[]): string {
    return lines.map(wordedText).reduce((first, second) => trans('common.two_sentences', { first, second }));
}

const BYTES_PER_MEGABYTE = 1024 * 1024;

/** A number of the weekly report as the page writes it: a size in whole megabytes, as every size on the instance's pages; a count; minutes. */
export function healthAmount(unit: HealthUnit, value: number): string {
    switch (unit) {
        case 'bytes':
            return trans('tasks.megabytes', { size: formatNumber(Math.round(value / BYTES_PER_MEGABYTE)) });
        case 'minutes':
            return trans('tasks.health_minutes', { count: formatNumber(value) });
        case 'count':
            return formatNumber(value);
    }
}

/** How a row moved since a week before ("+12 MB", "No change"); null when there is nothing a week old to compare with. */
export function healthChange(row: HealthRow): string | null {
    if (row.change === null) {
        return null;
    }

    if (row.change === 0) {
        return trans('tasks.health_no_change');
    }

    const amount = healthAmount(row.unit, Math.abs(row.change));

    return row.change > 0 ? trans('tasks.health_more', { amount }) : trans('tasks.health_less', { amount });
}
