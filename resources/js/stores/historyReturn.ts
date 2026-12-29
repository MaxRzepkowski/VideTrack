import { reloadWholePage } from '@/stores/pageReloads';
import type { PlayingEntry, UserStatesMap } from '@/types/media';
import { router } from '@inertiajs/vue3';

/*
 * Back and Forward bring a page back as the history kept it, older than the
 * server when a write came after it was left: the cards would show a title
 * unwatched again, and a click on one would log a second viewing.
 *
 * The writes sent from this tab are counted across page loads (a page Back
 * brings back may be from before the last full load). Every history entry is
 * stamped with the count its page was served at, in the entry's remembered
 * state, which Inertia keeps with it; a page that comes back stamped below
 * the count is reloaded once. With no write since, nothing is asked.
 */
const WRITES_SENT = 'videtrack.library-writes';
const ENTRY_STAMP = 'libraryWrites';

function writesSoFar(): number {
    return Number(window.sessionStorage.getItem(WRITES_SENT) ?? 0);
}

function stampEntry(writes: number): void {
    router.remember(writes, ENTRY_STAMP);
}

type Readings = Record<string, { entry: PlayingEntry | null; states: UserStatesMap }>;

/** Reading previews belong to this viewer's history entry, until the next library write. */
export function restoredReadings(viewer: number): Readings {
    const saved = router.restore<{ writes: number; readings: Readings }>(`reading:${viewer}`);

    return saved?.writes === writesSoFar() ? saved.readings : {};
}

export function rememberReading(viewer: number, series: string, entry: PlayingEntry | null, states: UserStatesMap): void {
    // A write after the dashboard was served takes the regular reload path.
    // A fresh visit already has the server's whole shelf.
    if (router.restore(ENTRY_STAMP) !== writesSoFar()) return;

    const readings = { ...restoredReadings(viewer), [series]: { entry, states } };
    router.remember({ writes: writesSoFar(), readings }, `reading:${viewer}`);
}

function countWrite(): number {
    const writes = writesSoFar() + 1;
    window.sessionStorage.setItem(WRITES_SENT, String(writes));

    return writes;
}

/** The preferences redirect already has the saved values. Earlier pages still have the old choices. */
export function preferencesSaved(): void {
    stampEntry(countWrite());
}

// Writes on their way: a page brought back while one is out is read once it
// lands, or the reload could answer from before it.
const writesOut = new Set<Promise<boolean>>();

// Writes made after Back brought a page back wait for its reload: a toggle
// reads the state it flips when its request goes out, and the state the
// history kept may be older than the server's.
let pageSettling: Promise<void> | null = null;
// Counts the pages arrived at: a page left before the writes out landed is
// not reloaded, the page the user went on to is not this one.
let arrivals = 0;

function pageBack(stamp: unknown): void {
    const stamped = typeof stamp === 'number' ? stamp : 0;
    const arrival = arrivals;
    const settling = Promise.allSettled([...writesOut]).then(() => {
        const writes = writesSoFar();

        return writes > stamped && arrival === arrivals ? reloadWholePage(() => stampEntry(writes)) : undefined;
    });

    pageSettling = settling;
    void settling.then(() => {
        if (pageSettling === settling) {
            pageSettling = null;
        }
    });
}

/** Sends a write, counted, once a page Back brought back has settled; straight away otherwise, in the click that made it. */
export function sendWrite(send: () => Promise<boolean>): Promise<boolean> {
    const go = () => {
        countWrite();

        return send();
    };
    const out = pageSettling === null ? go() : pageSettling.then(go);
    const done = () => writesOut.delete(out);

    writesOut.add(out);
    out.then(done, done);

    return out;
}

/** A page served fresh is stamped with the writes so far; one the history brought back is reloaded when a write came after its stamp. */
export function followHistory(): void {
    router.on('navigate', (event) => {
        const { page, type } = event.detail;

        arrivals += 1;
        pageSettling = null;

        if (type === 'history') {
            pageBack(page.rememberedState[ENTRY_STAMP]);
        } else {
            stampEntry(writesSoFar());
        }
    });
}
