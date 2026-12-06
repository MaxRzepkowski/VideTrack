import type { PendingVisit, VisitOptions } from '@inertiajs/core';
import { onBeforeUnmount, watch } from 'vue';

/*
 * An open dialog (a sheet on a phone) or a dirty draft holds an entry of its own in the browser history, on top of
 * the page's. Back (a phone's back gesture included) then lands on the page's entry instead of leaving it: the
 * dialog closes, the draft asks first, and the page stays as it is.
 *
 * The extra entry repeats the page's own state, and Inertia, which repaints a page from the state of whatever entry
 * Back lands on, never sees the move: the capture listener stops the event before Inertia's own. Inertia drops
 * unknown keys from the state whenever it saves the scroll, so the entries are counted here, not marked in it.
 */

export interface HistoryGuard {
    /** Back left this guard's entry: close the dialog, or ask about the draft. */
    back: () => void;
    /** Asked before a visit leaves the page while the entry is held; the visit goes once it answers true. */
    leave?: () => Promise<boolean>;
}

interface Entry {
    guard: HistoryGuard;
    /** Let go while a newer entry stood above it: taken off together with that one. */
    released: boolean;
    /** The page the entry was put on: a visit no guard held back has left it behind. */
    path: string;
    /** The address of the entry under it, so a jump through the history to another one is told apart from a step back. */
    under: string;
}

// The entries this page holds, the newest last.
const entries: Entry[] = [];
// Moves back through the history made here to take entries off. Each answers with one `popstate` of its own, which
// puts the state of the entry left behind back in place: Inertia saves a reload or a form's answer into the entry on
// top, and the page's entry under it must not be left holding the older one.
const ownMoves: { state: unknown; href: string }[] = [];
// What waits for the entries to be gone: a visit made again, Back taken for real.
const afterMoves: (() => void)[] = [];

function currentPath(): string {
    return window.location.pathname;
}

function currentAddress(): string {
    return window.location.pathname + window.location.search;
}

/** A visit to another page: not a reload of this one (a write made in a dialog asks for those), a prefetch or a save. */
function leavesPage(visit: Pick<PendingVisit, 'method' | 'prefetch' | 'url'>): boolean {
    return visit.method === 'get' && !visit.prefetch && visit.url.pathname + visit.url.search !== currentAddress();
}

// A visit no guard held back (a form's answer sending the user elsewhere) left
// the entries under the next page: they are not this page's to take off.
function dropLeftBehind(): void {
    if (entries.some((entry) => entry.path !== currentPath())) {
        entries.splice(0);
    }
}

function moveBack(count: number): void {
    entries.splice(-count);
    ownMoves.push({ state: window.history.state, href: window.location.href });
    window.history.go(-count);
}

/** Puts an entry for `guard` on top of the page's; one made while entries are still coming off waits for them. */
export function hold(guard: HistoryGuard): void {
    dropLeftBehind();

    if (ownMoves.length > 0) {
        afterMoves.push(() => hold(guard));

        return;
    }

    if (entries.some((entry) => entry.guard === guard)) {
        return;
    }

    window.history.pushState(window.history.state, '');
    entries.push({ guard, released: false, path: currentPath(), under: currentAddress() });
}

/** The dialog closed or the draft was saved: its entry comes off, with any let go beneath it. */
export function release(guard: HistoryGuard): void {
    dropLeftBehind();
    const entry = entries.find((candidate) => candidate.guard === guard);

    if (entry === undefined) {
        return;
    }

    entry.released = true;
    const top = entries.at(-1);

    if (top !== entry) {
        return;
    }

    let count = 0;

    while (entries.at(-1 - count)?.released) {
        count += 1;
    }

    moveBack(count);
}

/** Runs `then` once no entry is left: the ones held come off first. */
export function leaveThen(then: () => void): void {
    dropLeftBehind();

    if (entries.length === 0 && ownMoves.length === 0) {
        then();

        return;
    }

    afterMoves.push(then);

    if (entries.length > 0) {
        moveBack(entries.length);
    }
}

function onPopstate(event: PopStateEvent): void {
    const own = ownMoves.shift();

    if (own !== undefined) {
        event.stopImmediatePropagation();
        window.history.replaceState(own.state, '', own.href);

        if (ownMoves.length === 0) {
            afterMoves.splice(0).forEach((then) => then());
        }

        return;
    }

    const top = entries.at(-1);

    if (top === undefined) {
        return;
    }

    // Back jumped several entries at once (the browser's history list), past the page: Inertia takes the visit, and
    // the dialogs close as any visit closes them.
    if (currentAddress() !== top.under) {
        entries.splice(0);

        return;
    }

    // The page's entry keeps the state it had when the dialog opened; a reload made in the dialog follows a write,
    // and the page, brought back from there later, is reloaded for that write ({@see followHistory}).
    event.stopImmediatePropagation();
    entries.pop();

    let released = 0;

    while (entries.at(-1 - released)?.released) {
        released += 1;
    }

    if (released > 0) {
        moveBack(released);
    }

    top.guard.back();
}

let installed = false;

/**
 * Listens to Back before Inertia does. Called at boot, ahead of Inertia's own listener; capturing on the window
 * keeps it first all the same.
 */
export function installHistoryGuard(): void {
    if (installed) {
        return;
    }

    installed = true;
    window.addEventListener('popstate', onPopstate, { capture: true });
}

type HeldVisit = Pick<PendingVisit, 'method' | 'prefetch' | 'url' | 'only' | 'except' | 'preserveScroll' | 'preserveState' | 'replace'>;

/**
 * A visit about to leave the page while entries are held. The entries come off first, after the drafts said yes,
 * and `remake` makes the visit again once they are gone: a visit made on top of them would leave them in the
 * history, and Back from the next page would land on a copy of this one. The visits away (links, menus, the
 * palette) carry no callbacks, so the visit's own options are all it needs. Answers whether the visit was held back.
 */
export function holdVisit(visit: HeldVisit, remake: (url: URL, options: VisitOptions) => void): boolean {
    dropLeftBehind();

    if ((entries.length === 0 && ownMoves.length === 0) || !leavesPage(visit)) {
        return false;
    }

    const asking = entries.find((entry) => entry.guard.leave !== undefined)?.guard.leave;
    const { method, only, except, preserveScroll, preserveState, replace } = visit;

    void (asking?.() ?? Promise.resolve(true)).then((go) => {
        if (go) {
            leaveThen(() => remake(visit.url, { method, only, except, preserveScroll, preserveState, replace }));
        }
    });

    return true;
}

/** Holds an entry while `held` answers true, and lets it go when it no longer does or the component goes. */
export function useHistoryGuard(held: () => boolean, guard: HistoryGuard): void {
    watch(
        held,
        (now) => {
            if (now) {
                hold(guard);
            } else {
                release(guard);
            }
        },
        { immediate: true },
    );

    onBeforeUnmount(() => release(guard));
}
