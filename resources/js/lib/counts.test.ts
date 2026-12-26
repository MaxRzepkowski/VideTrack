import { countLabel } from '@/lib/counts';
import { setPageProps } from '@/test/page';
import { describe, expect, it } from 'vitest';

describe('countLabel', () => {
    it('picks the plural form by the number', () => {
        expect(countLabel('common.count_episode', 1)).toBe('1 episode');
        expect(countLabel('common.count_episode', 2)).toBe('2 episodes');
    });

    it('groups the digits as the reader’s language does', () => {
        expect(countLabel('common.count_item', 12030)).toBe('12,030 items');

        setPageProps({ locale: 'de', languageTag: 'de-DE' });
        expect(countLabel('common.count_item', 12030)).toBe('12.030 items');
    });

    it('fills the other placeholders beside the count', () => {
        expect(countLabel('statistics.active_of_days', 1203, { percent: '40%' })).toContain('1,203');
        expect(countLabel('statistics.active_of_days', 1203, { percent: '40%' })).toContain('40%');
    });
});
