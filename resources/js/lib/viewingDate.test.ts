import { formatDateTime } from '@/lib/format';
import { viewingDate } from '@/lib/viewingDate';
import { expect, it } from 'vitest';

it('reads the moment of a viewing, and says when nobody knows it', () => {
    expect(viewingDate('2026-02-01T20:00:00Z')).toBe(formatDateTime('2026-02-01T20:00:00Z'));
    expect(viewingDate(null)).toBe('Date unknown');
});
