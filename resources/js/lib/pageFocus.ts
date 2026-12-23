/**
 * Where the cursor goes after an Inertia visit. A visit to another page
 * starts the reader at its main content, as a full page load would leave them
 * at the top, instead of on the page's body where the next Tab starts over
 * from the skip link. A visit that stays on the page (filters, paging, a
 * reload after a write) changes no path and leaves the cursor where it is.
 */
export function pageFocus(initialPath: string, focusMain: () => void): (url: string) => void {
    let path = initialPath;

    return (url: string) => {
        const next = new URL(url, window.location.origin).pathname;

        if (next !== path) {
            path = next;
            focusMain();
        }
    };
}

/** Puts the cursor at the start of the page's main content, where the next Tab starts inside the page. */
export function focusContent(): void {
    document.getElementById('content')?.focus({ preventScroll: true });
}

/** Starts a new page at its content, unless a field of it asked for the cursor and has it. */
export function startPage(): void {
    if (!document.activeElement?.matches('[autofocus]')) {
        focusContent();
    }
}
