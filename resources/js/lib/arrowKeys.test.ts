import { ACROSS, arrowMove, movedIndex } from '@/lib/arrowKeys';
import { describe, expect, it } from 'vitest';

describe('arrowMove', () => {
    it('moves one item on or back along a row by default', () => {
        expect(['ArrowRight', 'ArrowDown', 'ArrowLeft', 'ArrowUp'].map((key) => arrowMove(key))).toEqual([
            { by: 1 },
            { by: 1 },
            { by: -1 },
            { by: -1 },
        ]);
    });

    it('moves a grid by its own steps', () => {
        expect(arrowMove('ArrowRight', { right: 7, down: 1 })).toEqual({ by: 7 });
        expect(arrowMove('ArrowUp', { right: 7, down: 1 })).toEqual({ by: -1 });
    });

    it('goes to the ends on Home and End', () => {
        expect(arrowMove('Home')).toEqual({ to: 'first' });
        expect(arrowMove('End', ACROSS)).toEqual({ to: 'last' });
    });

    it('leaves to the page a key that makes no move', () => {
        expect(arrowMove('ArrowDown', ACROSS)).toBeNull();
        expect(arrowMove('Enter')).toBeNull();
    });
});

describe('movedIndex', () => {
    it('lands a step on or back, past the ends too, for the caller to stop or wrap', () => {
        expect(movedIndex({ by: 1 }, 2, 4)).toBe(3);
        expect(movedIndex({ by: 1 }, 3, 4)).toBe(4);
        expect(movedIndex({ by: -1 }, 0, 4)).toBe(-1);
    });

    it('lands on the first and the last item', () => {
        expect(movedIndex({ to: 'first' }, 2, 4)).toBe(0);
        expect(movedIndex({ to: 'last' }, 0, 4)).toBe(3);
    });
});
