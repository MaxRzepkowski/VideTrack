import { useListMoves, type ListWindow } from '@/composables/useListMoves';
import { describe, expect, it } from 'vitest';

// The second page of a list of 7, three to a page: positions 4, 5 and 6.
const window: ListWindow = { ids: [40, 50, 60], offset: 3, total: 7 };

function moves() {
    const sent: [number, number][] = [];
    const controls = useListMoves(
        () => window,
        (id, place) => sent.push([id, place]),
    );

    return { sent, controls };
}

describe('useListMoves', () => {
    it('steps a card one place either way, off the edge of the page too', () => {
        const { sent, controls } = moves();

        controls.move(50, 1);
        controls.move(40, -1);
        controls.move(60, 1);

        expect(sent).toEqual([
            [50, 6],
            [40, 3],
            [60, 7],
        ]);
    });

    it('jumps a card to the top or the bottom of the whole list, not of the page', () => {
        const { sent, controls } = moves();

        controls.moveToEdge(50, 'top');
        controls.moveToEdge(50, 'bottom');

        expect(sent).toEqual([
            [50, 1],
            [50, 7],
        ]);
    });

    it('drops a dragged card into the place of the one it lands on', () => {
        const { sent, controls } = moves();

        controls.startDrag(60);
        controls.dropOn(40);
        controls.endDrag();
        controls.dropOn(50);

        expect(sent).toEqual([[60, 4]]);
        expect(controls.dragId.value).toBeNull();
    });

    it('sends nothing for a move that goes nowhere', () => {
        const { sent, controls } = moves();
        const edge = useListMoves(
            () => ({ ids: [10, 20], offset: 0, total: 2 }),
            (id, place) => sent.push([id, place]),
        );

        controls.startDrag(40);
        controls.dropOn(40);
        controls.move(99, 1);
        edge.move(10, -1);
        edge.move(20, 1);
        edge.moveToEdge(10, 'top');

        expect(sent).toEqual([]);
    });

    it('knows the first and the last card of the whole list', () => {
        const { controls } = moves();
        const first = useListMoves(
            () => ({ ids: [10, 20], offset: 0, total: 2 }),
            () => undefined,
        );

        expect(controls.isFirst(40)).toBe(false);
        expect(controls.isLast(60)).toBe(false);
        expect(first.isFirst(10)).toBe(true);
        expect(first.isLast(20)).toBe(true);
    });
});
