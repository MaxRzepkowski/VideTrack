import { daysBetween, relativeTime } from '@/lib/dates';
import { describe, expect, it } from 'vitest';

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
