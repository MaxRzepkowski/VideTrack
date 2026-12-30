import { daysBetween, relativeDay, relativeTime, startOfViewerDay } from '@/lib/dates';
import { setPageProps, setPreferences } from '@/test/page';
import { describe, expect, it, vi } from 'vitest';

function viewerIn(timezone: string, now: string): void {
    vi.setSystemTime(new Date(now));
    setPreferences({ timezone });
}

describe('relativeTime', () => {
    it('says how long ago in the largest whole unit', () => {
        expect(relativeTime('2026-10-10T10:00:00Z')).toBe('2 hours ago');
        expect(relativeTime('2026-10-09T12:00:00Z')).toBe('yesterday');
        expect(relativeTime('2026-10-10T11:59:40Z')).toBe('this minute');
        expect(relativeTime('2026-10-24T12:00:00Z')).toBe('in 2 weeks');
        expect(relativeTime(null)).toBeNull();
    });
});

describe('daysBetween', () => {
    it('counts days between calendar dates', () => {
        expect(daysBetween('2025-01-06', '2025-12-31')).toBe(359);
        expect(daysBetween('2026-03-30', '2026-03-28')).toBe(-2);
    });
});

describe('relativeDay', () => {
    it.each([
        // 21:00 on the 5th in Warsaw is 20:00 UTC: four hours short of the day in UTC, a day away for the viewer.
        ['Europe/Warsaw', '2026-12-05T20:00:00Z'],
        // 20:00 on the 5th in New York is already the 6th in UTC.
        ['America/New_York', '2026-12-06T01:00:00Z'],
    ])("counts a day with no hour in the viewer's days (%s)", (timezone, now) => {
        viewerIn(timezone, now);

        expect(relativeDay('2026-12-06')).toBe('tomorrow');
        expect(relativeDay('2026-12-05')).toBe('today');
        expect(relativeDay('2026-12-04')).toBe('yesterday');
    });

    it('says how far in the largest whole unit, in the page language', () => {
        viewerIn('UTC', '2026-10-10T12:00:00Z');

        expect(relativeDay('2026-10-13')).toBe('in 3 days');
        expect(relativeDay('2026-10-24')).toBe('in 2 weeks');
        expect(relativeDay('2026-12-20')).toBe('in 2 months');
        expect(relativeDay('2028-10-10')).toBe('in 2 years');

        setPageProps({ locale: 'pl', languageTag: 'pl-PL' });
        expect(relativeDay('2026-10-11')).toBe('jutro');
    });
});

describe('startOfViewerDay', () => {
    it('starts a day at the first valid hour when midnight is skipped', () => {
        viewerIn('America/Sao_Paulo', '2018-11-04T15:00:00Z');
        expect(startOfViewerDay('2018-11-04').toISOString()).toBe('2018-11-04T03:00:00.000Z');
    });

    it("is the day's midnight on the viewer's clock", () => {
        viewerIn('America/Los_Angeles', '2026-12-05T12:00:00Z');
        expect(startOfViewerDay('2026-12-06').toISOString()).toBe('2026-12-06T08:00:00.000Z');

        viewerIn('Europe/Warsaw', '2026-12-05T12:00:00Z');
        expect(startOfViewerDay('2026-12-06').toISOString()).toBe('2026-12-05T23:00:00.000Z');
        expect(() => startOfViewerDay('2026-12')).toThrow();
    });
});
