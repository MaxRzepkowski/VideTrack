import { entryCorrection } from '@/lib/entryCorrection';
import { mediaSummary, useMediaTypes } from '@/test/factories';
import type { PlayEntry } from '@/types/media';
import { beforeEach, describe, expect, it } from 'vitest';

const game = mediaSummary({ type: 'game' });
const played = (overrides: Partial<PlayEntry> = {}): PlayEntry => ({
    id: 7,
    watchedAt: '2016-01-01T12:00:41Z',
    outcome: 'completed',
    amount: 61,
    cycle: 1,
    source: null,
    ...overrides,
});
const kept = { mode: 'recorded', at: '2016-01-01T12:00:41Z' } as const;

beforeEach(() => useMediaTypes());

describe('entryCorrection', () => {
    it('sends nothing for an entry left as it was', () => {
        expect(entryCorrection(game, played({ amount: 120 }), kept, '2')).toBeNull();
        expect(entryCorrection(game, played({ amount: 120, watchedAt: null }), { mode: 'unknown', at: 'unknown' }, '2')).toBeNull();
    });

    it('sends only the part that was changed', () => {
        expect(entryCorrection(game, played({ amount: 120 }), { mode: 'release', at: 'release' }, '2')).toEqual({ watched_at: 'release' });
        expect(entryCorrection(game, played({ amount: 120 }), kept, 3)).toEqual({ amount: 180 });
    });

    it('sends both parts, a cleared count among them', () => {
        expect(entryCorrection(game, played({ amount: 120 }), { mode: 'unknown', at: 'unknown' }, '')).toEqual({
            watched_at: 'unknown',
            amount: null,
        });
    });

    it('has no count to send for a film', () => {
        expect(entryCorrection(mediaSummary({ type: 'movie' }), played({ amount: null }), kept, '5')).toBeNull();
    });
});
