/**
 * Where the cursor goes when the row holding it is about to go: a control of
 * the next row (`pick`), else of the row before, else the page's main
 * content (or `fallback`). Worked out
 * before the removal, while the row still stands, and applied once it is
 * gone; otherwise the cursor drops to the top of the page with the row.
 */
export function cursorAfterRemoval(
    trigger: Element,
    rows: string,
    pick: (row: Element) => HTMLElement | null,
    fallback: () => HTMLElement | null = () => document.getElementById('content'),
): () => void {
    const own = trigger.closest(rows);
    const all = [...document.querySelectorAll(rows)];
    const at = own === null ? -1 : all.indexOf(own);
    const neighbour = at === -1 ? null : (all[at + 1] ?? all[at - 1] ?? null);

    return () => {
        const target = neighbour?.isConnected ? pick(neighbour) : null;

        (target ?? fallback())?.focus();
    };
}
