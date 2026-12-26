import { emptyResults } from '@/lib/emptyResults';
import { describe, expect, it } from 'vitest';

describe('emptyResults', () => {
    it('names the search that found nothing, whatever else narrows the page', () => {
        expect(emptyResults({ q: 'lost', filtered: false }, 'Nothing yet.')).toBe('No results for “lost”.');
        expect(emptyResults({ q: 'lost', filtered: true }, 'Nothing yet.')).toBe('No results for “lost”.');
    });

    it('blames the filters when only they narrow the page', () => {
        expect(emptyResults({ q: null, filtered: true }, 'Nothing yet.')).toBe('Nothing matches these filters.');
    });

    it('says what the page says of itself when nothing narrows it', () => {
        expect(emptyResults({ q: null, filtered: false }, 'Nothing yet.')).toBe('Nothing yet.');
        expect(emptyResults({ filtered: false }, 'Nothing yet.')).toBe('Nothing yet.');
    });
});
