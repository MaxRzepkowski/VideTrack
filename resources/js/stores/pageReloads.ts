import { router } from '@inertiajs/vue3';

/*
 * What the page refreshes after a write: props of its own that depend on the
 * library (Up Next, a panel's entries), registered while the page is mounted.
 * It runs inside the write, so the loader stays up until the props land.
 *
 * Inertia runs reloads side by side, and the later one to land wins — an
 * older answer could put a picture from before the newest write back on the
 * page. So reloads go one at a time: a write that lands while one is out
 * joins the next, which starts after it and carries everything asked so far.
 */
const pageReloads = new Map<symbol, string[]>();

export function reloadAfterWrites(only: string[]): () => void {
    const id = Symbol('page');

    pageReloads.set(id, only);

    return () => pageReloads.delete(id);
}

const askedProps = new Set<string>();
// The whole page is asked for, with what to do once it is in.
let wholePage: (() => void) | null = null;
let lastReload: Promise<void> = Promise.resolve();
let nextReload: Promise<void> | null = null;

function visitForProps(): Promise<void> {
    const only = [...new Set([...askedProps, ...[...pageReloads.values()].flat()])];
    const whole = wholePage;

    askedProps.clear();
    wholePage = null;

    if (whole !== null) {
        return new Promise((resolve) => {
            router.reload({ onSuccess: whole, onFinish: () => resolve() });
        });
    }

    if (only.length === 0) {
        return Promise.resolve();
    }

    return new Promise((resolve) => {
        router.reload({ only, onFinish: () => resolve() });
    });
}

function queueReload(): Promise<void> {
    nextReload ??= lastReload.then(() => {
        nextReload = null;

        return visitForProps();
    });
    lastReload = nextReload;

    return nextReload;
}

/** Reloads the props registered for the page, and `extra`, which the write itself knows it changed. */
export function reloadPage(extra: string[]): Promise<void> {
    for (const prop of extra) {
        askedProps.add(prop);
    }

    return queueReload();
}

/** Reloads every prop of the page, in turn with the reloads already asked; `loaded` runs once the page is in. */
export function reloadWholePage(loaded: () => void): Promise<void> {
    wholePage = loaded;

    return queueReload();
}

/** Leaving the page: what was asked for it, the whole page included, is not the next page's to reload. */
export function forgetAskedProps(): void {
    askedProps.clear();
    wholePage = null;
}
