import { prefersReducedMotion, scrollMotion } from '@/lib/motion';
import { afterEach, describe, expect, it, vi } from 'vitest';

/** The reader's system setting, as the browser answers a media query. */
function askForLessMotion(asked: boolean): void {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: asked && query === '(prefers-reduced-motion: reduce)' }));
}

afterEach(() => vi.unstubAllGlobals());

describe('motion', () => {
    it('glides where the reader did not ask for less motion', () => {
        askForLessMotion(false);

        expect(prefersReducedMotion()).toBe(false);
        expect(scrollMotion()).toBe('smooth');
    });

    it('lands at once for a reader who asked for less motion', () => {
        askForLessMotion(true);

        expect(prefersReducedMotion()).toBe(true);
        expect(scrollMotion()).toBe('auto');
    });
});
