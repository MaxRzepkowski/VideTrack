import { parseDay } from '@/lib/calendar';
import { dateTimeInputInstant, todayDateKey } from '@/lib/format';
import { pageLocale } from '@/lib/pageContext';

const DAY_MS = 86_400_000;

type UnitSteps = [Intl.RelativeTimeFormatUnit, number][];

const SECOND_STEPS: UnitSteps = [
    ['year', 60 * 60 * 24 * 365],
    ['month', 60 * 60 * 24 * 30],
    ['week', 60 * 60 * 24 * 7],
    ['day', 60 * 60 * 24],
    ['hour', 60 * 60],
    ['minute', 60],
];

const DAY_STEPS: UnitSteps = [
    ['year', 365],
    ['month', 30],
    ['week', 7],
    ['day', 1],
];

/** `amount` said in the largest whole unit of `steps` (largest first) it fills; under all of them, as no `smallest` at all. */
function inLargestUnit(amount: number, steps: UnitSteps, smallest: Intl.RelativeTimeFormatUnit): string {
    const format = new Intl.RelativeTimeFormat(pageLocale(), { numeric: 'auto' });

    for (const [unit, size] of steps) {
        if (Math.abs(amount) >= size) {
            return format.format(Math.trunc(amount / size), unit);
        }
    }

    return format.format(0, smallest);
}

/** Localized relative time of a moment, e.g. "2 hours ago" / "2 godziny temu". */
export function relativeTime(date: string | null): string | null {
    if (!date) {
        return null;
    }

    return inLargestUnit(Math.round((new Date(date).getTime() - Date.now()) / 1000), SECOND_STEPS, 'minute');
}

/** Whole days from one calendar day (YYYY-MM-DD) to another. */
export function daysBetween(from: string, to: string): number {
    return Math.round((parseDay(to).getTime() - parseDay(from).getTime()) / DAY_MS);
}

/**
 * How far a calendar day (YYYY-MM-DD) is from the viewer's today, counted in
 * their days: "tomorrow", "in 3 weeks". A day with no hour has nothing to
 * count to but the day itself, so it never reads as hours away, whatever the
 * gap between the viewer's clock and UTC.
 */
export function relativeDay(day: string): string {
    return inLargestUnit(daysBetween(todayDateKey(), day), DAY_STEPS, 'day');
}

/** The moment a calendar day (YYYY-MM-DD) begins on the viewer's clock. */
export function startOfViewerDay(day: string): Date {
    const start = dateTimeInputInstant(`${day}T00:00`);

    if (start === null) {
        throw new Error(`Not a calendar day: ${day}`);
    }

    return start;
}
