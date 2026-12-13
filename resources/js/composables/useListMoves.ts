import type { ReadAtSend } from '@/composables/useListActions';
import { ref, type Ref } from 'vue';

/** Where a page of a list stands in its manual order. */
export interface ListWindow {
    /** The positions on the page, first to last. */
    ids: number[];
    /** How many positions come before the page. */
    offset: number;
    /** How many positions the list holds. */
    total: number;
}

export interface ListMoves {
    /** The card being dragged, for its "lifted" look. */
    dragId: Ref<number | null>;
    startDrag(id: number): void;
    endDrag(): void;
    dropOn(targetId: number): void;
    move(id: number, delta: number): void;
    moveToEdge(id: number, edge: 'top' | 'bottom'): void;
    isFirst(id: number): boolean;
    isLast(id: number): boolean;
}

/**
 * Rearranging a page of a long list: drag & drop on the page, plus the step
 * and jump buttons for touch and keyboard, where drag & drop does not fire.
 * The page holds only its share of the order, so every move is one position
 * sent to a place in the whole list (1 being the first): a step off the edge
 * of the page carries the card onto the next one, and "top" is the top of the
 * list, not of the page. The grid follows once the server has the move, and
 * the place is read again when the move goes out, from the page the moves
 * before it left: two quick steps down are two places.
 */
export function useListMoves(page: () => ListWindow, send: (id: number, place: ReadAtSend<number>) => void): ListMoves {
    const dragId = ref<number | null>(null);

    // Where a card stands in the whole list, 1 being the first; 0 when it is not on the page.
    const placeOf = (id: number): number => {
        const index = page().ids.indexOf(id);

        return index === -1 ? 0 : page().offset + index + 1;
    };

    // Where to send the card, or null for a move that goes nowhere: the card
    // or its target off the page, a place outside the list, the place it holds.
    function placeFor(id: number, target: () => number): number | null {
        const from = placeOf(id);
        const place = target();

        return from === 0 || place < 1 || place > page().total || place === from ? null : place;
    }

    function moveTo(id: number, target: () => number): void {
        if (placeFor(id, target) !== null) {
            send(id, () => placeFor(id, target));
        }
    }

    function dropOn(targetId: number): void {
        const dragged = dragId.value;

        if (dragged !== null && dragged !== targetId) {
            moveTo(dragged, () => placeOf(targetId));
        }
    }

    return {
        dragId,
        startDrag: (id) => (dragId.value = id),
        endDrag: () => (dragId.value = null),
        dropOn,
        move: (id, delta) => moveTo(id, () => placeOf(id) + delta),
        moveToEdge: (id, edge) => moveTo(id, () => (edge === 'top' ? 1 : page().total)),
        isFirst: (id) => placeOf(id) === 1,
        isLast: (id) => placeOf(id) === page().total,
    };
}
