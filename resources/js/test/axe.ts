import axe from 'axe-core';

/**
 * Rules a DOM without a browser cannot judge. happy-dom lays nothing out and
 * reads no stylesheet, so it has no colours to compare; a component mounted
 * alone sits outside the page's landmarks, which the app's frame provides.
 * Neither can be judged here.
 */
const NEEDS_A_BROWSER = { 'color-contrast': { enabled: false }, region: { enabled: false } };

/**
 * How long a test that runs axe may take. axe reads every node of what renders, and a large page takes a few
 * seconds on a CI runner with every test file running beside it: about three times the time on a workstation, too
 * close to Vitest's default five seconds to pass every time.
 */
export const AXE_TIMEOUT = 15_000;

/**
 * The one rule of the browser's own stylesheet a check depends on: an element
 * with the `hidden` attribute is not there for anyone, a file input behind its
 * button included. happy-dom applies a stylesheet it is given, not this one.
 */
function withBrowserDefaults(): void {
    if (document.getElementById('browser-defaults') === null) {
        const style = document.createElement('style');
        style.id = 'browser-defaults';
        style.textContent = '[hidden] { display: none; }';
        document.head.append(style);
    }
}

/**
 * Fails the test with every rule axe finds broken in what `root` renders: a
 * control without a name, a label pointing nowhere, a heading out of order.
 *
 * A component mounted on its own is read inside a `<main>`, where the app
 * draws it, so its `<header>` is a section's header and not a second banner.
 * A dialog renders through a portal: pass its element, found in the document.
 */
export async function expectAccessible(root: Element | { readonly element: Node }): Promise<void> {
    const element = root instanceof Element ? root : root.element;

    if (!(element instanceof Element)) {
        throw new Error('Nothing rendered to read.');
    }

    withBrowserDefaults();

    const host = element.isConnected ? null : document.createElement('main');

    if (host !== null) {
        // The app's mount point, so every root of a component with several is read.
        host.append((element.parentElement ?? element).cloneNode(true));
        document.body.append(host);
    }

    try {
        const { violations } = await axe.run(host ?? element, { rules: NEEDS_A_BROWSER });

        if (violations.length > 0) {
            throw new Error(`axe found:\n${violations.map(describe).join('\n')}`);
        }
    } finally {
        host?.remove();
    }
}

function describe(violation: axe.Result): string {
    const nodes = violation.nodes.map((node) => `    ${node.html.slice(0, 200)}`).join('\n');

    return `  ${violation.id}: ${violation.help}\n${nodes}`;
}
