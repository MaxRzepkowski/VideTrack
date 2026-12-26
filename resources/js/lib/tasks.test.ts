import { taskRun } from '@/test/factories';
import type { ScheduleEntry, TaskRunStatus, WordedLine } from '@/types/generated';
import { loadLanguageAsync } from 'laravel-vue-i18n';
import { describe, expect, it } from 'vitest';
import { hasWorkUnderWay, healthAmount, healthChange, isUnderWay, levelLook, statusLook, wordedParagraph, wordedText, writtenMoment } from './tasks';

describe('statusLook', () => {
    it("words every ending in the reader's language", () => {
        expect(statusLook('pending').label).toBe('Pending');
        expect(statusLook('started').spin).toBe(true);
        expect(statusLook('success').tone).toBe('text-success');
        expect(statusLook('failure').tone).toBe('text-danger');
    });
});

describe('isUnderWay', () => {
    it('is a run queued or at work, not one that ended or never was', () => {
        expect(isUnderWay('pending')).toBe(true);
        expect(isUnderWay('started')).toBe(true);
        expect(isUnderWay('success')).toBe(false);
        expect(isUnderWay(null)).toBe(false);
    });
});

describe('hasWorkUnderWay', () => {
    const entry = (lastStatus: TaskRunStatus | null): ScheduleEntry => ({
        name: 'refresh-collections',
        label: 'Refresh collections',
        frequency: 'tasks.weekly',
        nextRunAt: '2026-10-12T05:00:00+00:00',
        lastRunAt: '2026-10-10T11:58:00+00:00',
        lastStatus,
        runningSince: null,
    });

    it('asks again while a run of its own or a scheduled task is at work', () => {
        expect(hasWorkUnderWay({ runs: [taskRun({ status: 'started' })], canClear: false, schedule: null })).toBe(true);
        expect(hasWorkUnderWay({ runs: [], canClear: false, schedule: [entry('pending')] })).toBe(true);
    });

    it('rests once everything is over, with or without a schedule', () => {
        expect(hasWorkUnderWay({ runs: [taskRun()], canClear: true, schedule: null })).toBe(false);
        expect(hasWorkUnderWay({ runs: [taskRun()], canClear: true, schedule: [entry('success')] })).toBe(false);
    });
});

describe('levelLook', () => {
    it('reads a check line in the colours of a run', () => {
        expect(levelLook('ok').tone).toBe(statusLook('success').tone);
        expect(levelLook('warning').tone).toBe('text-status-onhold');
        expect(levelLook('problem').tone).toBe(statusLook('failure').tone);
    });
});

describe('writtenMoment', () => {
    it('writes a moment of today by its hour, and one of another day with its date', () => {
        expect(writtenMoment('2026-10-10T10:30:00Z')).toBe('10:30 AM');
        expect(writtenMoment('2026-10-08T10:30:00Z')).toBe('Oct 8, 2026, 10:30 AM');
    });
});

describe('wordedText', () => {
    it('writes its moments into the sentence', () => {
        expect(wordedText({ text: 'Last answered at :time.', moments: { time: '2026-10-08T10:30:00Z' } })).toBe(
            'Last answered at Oct 8, 2026, 10:30 AM.',
        );
    });

    it('leaves a sentence without moments as it came', () => {
        expect(wordedText({ text: 'TMDB answers.', moments: {} })).toBe('TMDB answers.');
    });
});

const MB = 1024 * 1024;

describe('healthAmount', () => {
    it('writes sizes in whole megabytes, their digits grouped', () => {
        expect(healthAmount('bytes', 120.4 * MB)).toBe('120 MB');
        expect(healthAmount('bytes', 32154 * MB)).toBe('32,154 MB');
    });

    it('writes counts and minutes with their digits grouped', () => {
        expect(healthAmount('count', 12345)).toBe('12,345');
        expect(healthAmount('minutes', 14)).toBe('14 min');
    });
});

describe('healthChange', () => {
    it('signs a change, says when there is none, and is silent with nothing a week old', () => {
        expect(healthChange({ label: 'Database', unit: 'bytes', value: 120 * MB, change: 12 * MB })).toBe('+12 MB');
        expect(healthChange({ label: 'Free disk space', unit: 'bytes', value: 31 * 1024 * MB, change: -614 * MB })).toBe('−614 MB');
        expect(healthChange({ label: 'People', unit: 'count', value: 40, change: 0 })).toBe('No change');
        expect(healthChange({ label: 'Titles', unit: 'count', value: 1200, change: null })).toBeNull();
    });
});

describe('wordedParagraph', () => {
    const lines: WordedLine[] = [
        { text: 'One.', moments: {} },
        { text: 'Two.', moments: {} },
        { text: 'Three at :time.', moments: { time: '2026-10-10T10:30:00Z' } },
    ];

    it('runs the sentences together with a space between them', () => {
        expect(wordedParagraph(lines)).toBe('One. Two. Three at 10:30 AM.');
        expect(wordedParagraph(lines.slice(0, 1))).toBe('One.');
    });

    it('leaves no space in a language that writes none', async () => {
        await loadLanguageAsync('ja');

        expect(wordedParagraph(lines.slice(0, 2))).toBe('One.Two.');
    });
});
