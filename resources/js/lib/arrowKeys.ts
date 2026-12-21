/** How far each arrow moves through a row of items in page order: a calendar's week is seven days down the page. */
export interface ArrowSteps {
    right: number;
    down: number;
}

/** A row of items: every arrow goes on to the next one or back. */
export const IN_A_ROW: ArrowSteps = { right: 1, down: 1 };

/** Only left and right: a row laid out across, where up and down belong to the page. */
export const ACROSS: ArrowSteps = { right: 1, down: 0 };

/** Where a key takes the keyboard along a row: to one of its ends, or a number of items on or back. */
export type ArrowMove = { to: 'first' | 'last' } | { by: number };

/** The move an arrow, Home or End makes; null for any other key, which the row leaves to the page. */
export function arrowMove(key: string, steps: ArrowSteps = IN_A_ROW): ArrowMove | null {
    const by = { ArrowRight: steps.right, ArrowLeft: -steps.right, ArrowDown: steps.down, ArrowUp: -steps.down }[key];

    if (key === 'Home' || key === 'End') {
        return { to: key === 'Home' ? 'first' : 'last' };
    }

    return by === undefined || by === 0 ? null : { by };
}

/**
 * The index a move lands on in a row of `count` items, from `at`. A step past
 * either end lands outside the row: the caller stops there or wraps round.
 */
export function movedIndex(move: ArrowMove, at: number, count: number): number {
    if ('by' in move) {
        return at + move.by;
    }

    return move.to === 'first' ? 0 : count - 1;
}
