import { pageLocale, viewerTimeZone } from '@/lib/pageContext';

export interface LocalTimeInput {
    local: string;
    occurrence?: string;
}

/** A moment's wall time in the viewer's timezone, field by field. */
function wallTime(date: Date): Record<'year' | 'month' | 'day' | 'hour' | 'minute' | 'second', string> {
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: viewerTimeZone(),
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(date);
    const part = (type: Intl.DateTimeFormatPartTypes) => parts.find((p) => p.type === type)?.value ?? '00';

    return { year: part('year'), month: part('month'), day: part('day'), hour: part('hour'), minute: part('minute'), second: part('second') };
}

/**
 * A moment as a `datetime-local` field holds it: wall time in the viewer's
 * timezone, to the minute — the zone history shows its moments in, so the
 * field and the entry it writes read the same hour.
 */
export function localDateTimeInput(date: Date = new Date()): string {
    const { year, month, day, hour, minute } = wallTime(date);

    return `${year}-${month}-${day}T${hour}:${minute}`;
}

/** The same, telling the two apart where a clock change repeats the minute. */
export function localTimeInput(date: Date): LocalTimeInput {
    const local = localDateTimeInput(date);
    const options = dateTimeInputOptions(local);
    const occurrence = options.length > 1 ? options.findLast((option) => option <= date) : undefined;

    return occurrence ? { local, occurrence: occurrence.toISOString() } : { local };
}

/** How far the viewer's clock runs ahead of UTC at this moment, in milliseconds. */
function zoneOffset(at: number): number {
    const { year, month, day, hour, minute, second } = wallTime(new Date(at));

    return Date.UTC(Number(year), Number(month) - 1, Number(day), Number(hour), Number(minute), Number(second)) - Math.floor(at / 1000) * 1000;
}

const DAY_MS = 86_400_000;

/** Try the offsets on both sides of a clock change, including half-hour changes. */
function candidates(value: string): Date[] {
    if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(value)) {
        return [];
    }

    const naive = Date.parse(`${value}:00Z`);
    if (!Number.isFinite(naive)) {
        return [];
    }

    const offsets = new Set([zoneOffset(naive - DAY_MS), zoneOffset(naive), zoneOffset(naive + DAY_MS)]);

    return Array.from(offsets, (offset) => new Date(naive - offset)).sort((a, b) => a.getTime() - b.getTime());
}

/** A skipped minute has no instant. A repeated minute has two, earliest first. */
export function dateTimeInputOptions(value: string): Date[] {
    return candidates(value).filter((instant) => localDateTimeInput(instant) === value);
}

export function dateTimeInputInstant(value: string, occurrence?: string): Date | null {
    const options = dateTimeInputOptions(value);

    return options.length === 1 ? (options[0] ?? null) : (options.find((instant) => instant.toISOString() === occurrence) ?? null);
}

/** For a date alone, use the first midnight, or the start after a midnight gap. */
export function startOfViewerDay(day: string): Date {
    const start = candidates(`${day}T00:00`).find((instant) => localDateTimeInput(instant).startsWith(`${day}T`));

    if (!start) {
        throw new Error(`Not a calendar day: ${day}`);
    }

    return start;
}

export function clockOffset(instant: Date): string {
    return (
        new Intl.DateTimeFormat(pageLocale(), { timeZone: viewerTimeZone(), timeZoneName: 'longOffset' })
            .formatToParts(instant)
            .find((part) => part.type === 'timeZoneName')?.value ?? instant.toISOString()
    );
}
