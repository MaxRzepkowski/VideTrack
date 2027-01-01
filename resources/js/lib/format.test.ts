import {
    ALTERNATIVE_TITLES_SHOWN,
    alternativeTitlesLine,
    amountTerm,
    BADGE_COUNT_MAX,
    dateTimeInputInstant,
    durationTerms,
    durationTermsSpaced,
    episodeCode,
    formatBadgeCount,
    formatCalendarDate,
    formatCountOrNull,
    formatDateTime,
    formatDayKey,
    formatHourOfDay,
    formatMoney,
    formatNumber,
    formatReleaseDate,
    formatRuntime,
    formatShortDay,
    formatShortReleaseDate,
    formatTime,
    formatTimestampDate,
    formatTimestampRange,
    formatTotalRuntime,
    formatWatchTime,
    formatYearSpan,
    getInitials,
    localDateKey,
    localDateTimeInput,
    splitAtPlaceholder,
    splitLastWord,
    todayDateKey,
    versionLabel,
    withCount,
    yearsBetween,
} from '@/lib/format';
import { dateTimeInputOptions, localTimeInput } from '@/lib/localTime';
import { setPageProps } from '@/test/page';
import { loadLanguageAsync } from 'laravel-vue-i18n';
import { afterEach, describe, expect, it, vi } from 'vitest';

function prefer(preferences: Record<string, unknown>): void {
    setPageProps({ auth: { user: { id: 1, name: 'Alex', username: 'alex', preferences } } });
}

afterEach(() => vi.useRealTimers());

describe('codes', () => {
    it('pads an episode code', () => {
        expect(episodeCode(2, 9)).toBe('S02E09');
        expect(episodeCode(12, 105)).toBe('S12E105');
    });
});

describe('dates and times', () => {
    it('counts the years to a day the way a birthday does', () => {
        expect(yearsBetween('1964-09-02', '2026-09-01')).toBe(61);
        expect(yearsBetween('1964-09-02', '2026-09-02')).toBe(62);
        expect(yearsBetween('2000-02-29', '2026-02-28')).toBe(25);
        expect(yearsBetween('2000-02-29', '2026-03-01')).toBe(26);
    });

    it('never shifts a calendar date, wherever the viewer is', () => {
        prefer({ timezone: 'America/Los_Angeles' });

        expect(formatCalendarDate('1999-03-30')).toBe('March 30, 1999');
        expect(formatDayKey('2026-10-10')).toBe('Saturday, October 10, 2026');
        expect(formatCalendarDate(null)).toBeNull();
        expect(formatDayKey(null)).toBeNull();
    });

    it('says a release date only as far as it is known, from the stand-in day it arrives with', () => {
        prefer({ timezone: 'America/Los_Angeles' });

        expect(formatReleaseDate('2028-03-12')).toBe('March 12, 2028');
        expect(formatReleaseDate('2028-03-12', 'day')).toBe('March 12, 2028');
        expect(formatReleaseDate('2028-03-01', 'month')).toBe('March 2028');
        expect(formatReleaseDate('2028-03-31', 'quarter')).toBe('Q1 2028');
        expect(formatReleaseDate('2028-12-31', 'quarter')).toBe('Q4 2028');
        expect(formatReleaseDate('2028-12-31', 'year')).toBe('2028');
        expect(formatReleaseDate('2028-01-01', 'year')).toBe('2028');
        expect(formatReleaseDate(null, 'year')).toBeNull();

        setPageProps({ locale: 'pl', languageTag: 'pl-PL' });
        expect(formatReleaseDate('2028-03-01', 'month')).toBe('marzec 2028');
    });

    it("puts a timestamp on the viewer's own calendar", () => {
        prefer({ timezone: 'Europe/Warsaw' });

        expect(formatTimestampDate('2026-10-10T23:30:00Z')).toBe('October 11, 2026');
        expect(localDateKey('2026-10-10T23:30:00Z')).toBe('2026-10-11');

        prefer({ timezone: 'America/New_York' });
        expect(localDateKey('2026-10-10T23:30:00Z')).toBe('2026-10-10');
        expect(localDateKey(null)).toBe('');
    });

    it('follows the 12- or 24-hour preference, else the locale', () => {
        prefer({ timezone: 'UTC', time_format: '24' });
        expect(formatTime('2026-10-10T21:05:00Z')).toBe('21:05');

        prefer({ timezone: 'UTC', time_format: '12' });
        expect(formatTime('2026-10-10T21:05:00Z')).toBe('9:05 PM');

        prefer({ timezone: 'UTC', time_format: 'auto' });
        expect(formatDateTime('2026-10-10T21:05:00Z')).toBe('Oct 10, 2026, 9:05 PM');
        expect(formatTime(null)).toBeNull();
        expect(formatDateTime(null)).toBeNull();
    });

    it('writes a whole hour of the day in the time format the viewer prefers', () => {
        prefer({ timezone: 'Asia/Tokyo', time_format: '24' });
        expect(formatHourOfDay(8)).toBe('08:00');

        prefer({ timezone: 'Asia/Tokyo', time_format: '12' });
        expect(formatHourOfDay(8)).toBe('8:00 AM');
    });

    it('reads today in the viewer timezone', () => {
        vi.useFakeTimers({ now: new Date('2026-10-10T23:30:00Z') });
        prefer({ timezone: 'Asia/Tokyo' });

        expect(todayDateKey()).toBe('2026-10-11');
    });
});

describe('datetime-local fields', () => {
    it("holds the browser's wall time to the minute when the viewer chose no timezone", () => {
        prefer({});
        expect(localDateTimeInput(new Date(2026, 9, 10, 14, 5, 59))).toBe('2026-10-10T14:05');
        expect(dateTimeInputInstant('2026-10-10T14:05')).toEqual(new Date(2026, 9, 10, 14, 5));
    });

    it("holds and reads back wall time in the viewer's timezone, where history shows it", () => {
        prefer({ timezone: 'America/New_York' });

        expect(localDateTimeInput(new Date('2026-10-10T18:05:59Z'))).toBe('2026-10-10T14:05');
        expect(dateTimeInputInstant('2026-10-10T20:00')?.toISOString()).toBe('2026-10-11T00:00:00.000Z');
        // Either side of the clock change, each day with its own offset.
        expect(dateTimeInputInstant('2026-11-01T00:30')?.toISOString()).toBe('2026-11-01T04:30:00.000Z');
        expect(dateTimeInputInstant('2026-11-01T12:00')?.toISOString()).toBe('2026-11-01T17:00:00.000Z');
    });

    it('tells which of two repeated minutes a moment was, and nothing more for any other', () => {
        prefer({ timezone: 'Europe/Warsaw' });
        expect(localTimeInput(new Date('2026-10-25T00:30:10Z'))).toEqual({ local: '2026-10-25T02:30', occurrence: '2026-10-25T00:30:00.000Z' });
        expect(localTimeInput(new Date('2026-10-25T01:30:10Z'))).toEqual({ local: '2026-10-25T02:30', occurrence: '2026-10-25T01:30:00.000Z' });
        expect(localTimeInput(new Date('2026-10-10T12:05:59Z'))).toEqual({ local: '2026-10-10T14:05' });
    });

    it('rejects gaps and distinguishes both instants of a repeated minute', () => {
        prefer({ timezone: 'Europe/Warsaw' });
        expect(dateTimeInputInstant('2026-03-29T02:30')).toBeNull();
        expect(dateTimeInputInstant('2026-02-30T14:00')).toBeNull();
        expect(dateTimeInputInstant('2026-10-25T02:30')).toBeNull();
        const instants = dateTimeInputOptions('2026-10-25T02:30');
        expect(instants.map((date) => date.toISOString())).toEqual(['2026-10-25T00:30:00.000Z', '2026-10-25T01:30:00.000Z']);
        expect(instants.map(localDateTimeInput)).toEqual(['2026-10-25T02:30', '2026-10-25T02:30']);

        prefer({ timezone: 'Australia/Lord_Howe' });
        expect(dateTimeInputOptions('2026-04-05T01:45').map((date) => date.toISOString())).toEqual([
            '2026-04-04T14:45:00.000Z',
            '2026-04-04T15:15:00.000Z',
        ]);
        expect(dateTimeInputInstant('2026-10-04T02:15')).toBeNull();
    });

    it('reads nothing out of a value that is not a moment', () => {
        expect(dateTimeInputInstant('')).toBeNull();
        expect(dateTimeInputInstant('2026-10-10')).toBeNull();
    });
});

describe('durations and numbers', () => {
    it('writes a runtime as hours and minutes', () => {
        expect(formatRuntime(136)).toBe('2h 16min');
        expect(formatRuntime(45)).toBe('45min');
        expect(formatRuntime(0)).toBeNull();
        expect(formatRuntime(null)).toBeNull();
    });

    it('counts a whole item in days once it passes one, dropping empty parts', () => {
        expect(formatTotalRuntime(90)).toBe('1h 30min');
        expect(formatTotalRuntime(3 * 1440 + 20)).toBe('3d 20min');
        expect(formatTotalRuntime(1440 + 60)).toBe('1d 1h');
        expect(formatTotalRuntime(null)).toBeNull();
    });

    it('spells out watch time with the plural of each unit', () => {
        expect(formatWatchTime(3 * 1440 + 7 * 60 + 12)).toBe('3 days 7 hours 12 minutes');
        expect(formatWatchTime(1440 + 1)).toBe('1 day 1 minute');
        expect(formatWatchTime(0)).toBe('0 minutes');
        expect(durationTerms(60)).toEqual([{ value: '1', before: '', after: ' hour' }]);
        expect(durationTermsSpaced()).toBe(true);
        expect(() => amountTerm('3', 'days', ':value')).toThrow();
    });

    it('takes the units from the language', async () => {
        await loadLanguageAsync('zh_CN');

        try {
            expect(formatRuntime(136)).toBe('2 小时 16 分钟');
            expect(formatTotalRuntime(3 * 1440 + 20)).toBe('3 天 20 分钟');
            expect(formatWatchTime(1440 + 1)).toBe('1 天 1 分钟');
        } finally {
            await loadLanguageAsync('en');
        }
    });

    it('sets the terms side by side the way the language writes them', async () => {
        await loadLanguageAsync('ja');

        try {
            expect(formatRuntime(136)).toBe('2時間16分');
            expect(formatWatchTime(3 * 1440 + 7 * 60 + 12)).toBe('3日7時間12分');
            expect(durationTerms(60)).toEqual([{ value: '1', before: '', after: '時間' }]);
            expect(durationTermsSpaced()).toBe(false);
        } finally {
            await loadLanguageAsync('en');
        }
    });

    it('formats numbers and money for the UI language', () => {
        expect(formatNumber(1234567)).toBe('1,234,567');
        expect(formatNumber(12.5, 1)).toBe('12.5');
        expect(formatMoney(150000000)).toBe('$150,000,000');
        expect(formatMoney(0)).toBeNull();
        expect(formatMoney(undefined)).toBeNull();

        setPageProps({ locale: 'pl', languageTag: 'pl-PL' });
        expect(formatNumber(12.5, 1)).toBe('12,5');
        expect(formatNumber(1234567)).toBe('1 234 567');
    });
});

describe('getInitials', () => {
    it('takes the first and the last name, whatever the spacing', () => {
        expect(getInitials('Jan Kowalski')).toBe('JK');
        expect(getInitials('anna maria nowak')).toBe('AN');
        expect(getInitials('Jan  Kowalski ')).toBe('JK');
        expect(getInitials('cher')).toBe('C');
    });

    it('has nothing for no name', () => {
        expect(getInitials('')).toBe('');
        expect(getInitials(undefined)).toBe('');
    });
});

describe('splitLastWord', () => {
    it('cuts a fact before its last word, keeping the space with the head', () => {
        expect(splitLastWord('about every other day')).toEqual({ head: 'about every other ', last: 'day' });
        expect(splitLastWord('2026')).toEqual({ head: '', last: '2026' });
    });
});

describe('splitAtPlaceholder', () => {
    it("cuts a sentence where its element goes, in the language's own order", () => {
        expect(splitAtPlaceholder('Or, return to :login', ':login')).toEqual({ before: 'Or, return to ', after: '' });
        expect(splitAtPlaceholder('Zobacz :title teraz', ':title')).toEqual({ before: 'Zobacz ', after: ' teraz' });
    });

    it('says when the sentence carries no placeholder', () => {
        expect(splitAtPlaceholder('Plain text', ':license')).toEqual({ before: 'Plain text', after: null });
    });
});

describe('formatCountOrNull', () => {
    it('formats a count that came, and says nothing for one that did not', () => {
        expect(formatCountOrNull(1200)).toBe(formatNumber(1200));
        expect(formatCountOrNull(null)).toBeNull();
        expect(formatCountOrNull('12')).toBeNull();
    });
});

describe('formatYearSpan', () => {
    it('spans the years a series ran, says "since" while it runs, and keeps a bare start otherwise', () => {
        expect(formatYearSpan('1989-08-25', '2021-05-01', false)).toBe('1989–2021');
        expect(formatYearSpan('2014-01-01', '2014-11-01', false)).toBe('2014');
        expect(formatYearSpan('1989-08-25', null, true)).toBe('Since 1989');
        expect(formatYearSpan('1989-08-25', null, false)).toBe('1989');
        expect(formatYearSpan(null, '2021-05-01', false)).toBeNull();
    });
});

describe('alternativeTitlesLine', () => {
    it('lists the first few other names on one line, and nothing without any', () => {
        const names = Array.from({ length: ALTERNATIVE_TITLES_SHOWN + 1 }, (_, index) => `Name ${index + 1}`);

        expect(alternativeTitlesLine(names)).toBe(names.slice(0, ALTERNATIVE_TITLES_SHOWN).join(', '));
        expect(alternativeTitlesLine(['AoT'])).toBe('AoT');
        expect(alternativeTitlesLine([])).toBeNull();
        expect(alternativeTitlesLine(null)).toBeNull();
        expect(alternativeTitlesLine(undefined)).toBeNull();
    });
});

describe('withCount', () => {
    it('words a label with its count through one translation', () => {
        expect(withCount('Movies', 12)).toBe('Movies (12)');
    });
});

describe('versionLabel', () => {
    it('prefixes a release number and leaves a build label alone', () => {
        expect(versionLabel('1.4.0')).toBe('v1.4.0');
        expect(versionLabel('dev')).toBe('dev');
        expect(versionLabel('main-0123abc')).toBe('main-0123abc');
    });
});

describe('short dates for a button', () => {
    it('reads a known release day short, and a vaguer one as far as it is known', () => {
        expect(formatShortReleaseDate('1995-12-15')).toBe('Dec 15');
        expect(formatShortReleaseDate('2028-01-01', 'year')).toBe('2028');
    });

    it('reads the day of a moment short', () => {
        expect(formatShortDay(new Date('2026-11-20T21:30:00Z'))).toBe('Nov 20');
    });

    it('spans two days, or names one when both fall on it', () => {
        expect(formatTimestampRange('2026-09-01T20:00:00Z', '2026-10-01T20:00:00Z')).toMatch(/^September 1\s–\sOctober 1, 2026$/u);
        expect(formatTimestampRange('2026-09-01T10:00:00Z', '2026-09-01T20:00:00Z')).toBe('September 1, 2026');
    });
});

describe('formatBadgeCount', () => {
    it('shows a count as it is, and past what a badge holds as the most and a plus', () => {
        expect(formatBadgeCount(3)).toBe('3');
        expect(formatBadgeCount(BADGE_COUNT_MAX)).toBe(String(BADGE_COUNT_MAX));
        expect(formatBadgeCount(BADGE_COUNT_MAX + 1)).toBe(`${BADGE_COUNT_MAX}+`);
    });
});
